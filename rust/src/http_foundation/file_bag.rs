use ext_php_rs::exception::PhpResult;
use ext_php_rs::ffi::{ZEND_INTERNAL_FUNCTION, ext_php_rs_executor_globals};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::headers::{builtin, cb, owned_reference, put, text};
use crate::registry::{array, copy, key_value, pending_exception};
use crate::values::CheckedCall;

const FILE_KEYS: [&str; 6] = ["error", "full_path", "name", "size", "tmp_name", "type"];

#[derive(PartialEq, Eq, Debug)]
enum FileSite {
    Constructor,
    Conversion,
}

impl FileSite {
    fn resolve(scope: &[u8], method: &[u8]) -> Option<Self> {
        if scope != br"Symfony\Component\HttpFoundation\FileBag" {
            return None;
        }
        match method {
            b"__construct" => Some(Self::Constructor),
            b"convertFileInformation" | b"fixPhpFilesArray" => Some(Self::Conversion),
            _ => None,
        }
    }

    fn current() -> Option<Self> {
        // SAFETY: No PHP code runs while inspecting the live frames. A
        // frameless call already points to its caller. Only the enum escapes.
        unsafe {
            let globals = ext_php_rs_executor_globals().as_ref()?;
            let frame = globals.current_execute_data.as_ref()?;
            let mut function = frame.func.as_ref()?;
            if u32::from(function.type_) == ZEND_INTERNAL_FUNCTION {
                function = frame.prev_execute_data.as_ref()?.func.as_ref()?;
            }
            Self::resolve(
                function.common.scope.as_ref()?.name.as_ref()?.as_bytes(),
                function.common.function_name.as_ref()?.as_bytes(),
            )
        }
    }
}

fn exact_keys(row: &ZendHashTable) -> bool {
    row.len() == 5 + usize::from(row.get("full_path").is_some())
        && FILE_KEYS
            .iter()
            .all(|key| *key == "full_path" || row.get(*key).is_some())
}

fn missing_upload(value: &Zval) -> bool {
    let Some(entries) = value.array().and_then(super::dense_buckets) else {
        return false;
    };
    let mut seen = 0;
    for entry in entries {
        // SAFETY: A non-null key is a Zend string owned by the borrowed row.
        let Some(name) = (unsafe { entry.key.as_ref() }) else {
            return false;
        };
        let (field, valid) = match name.as_bytes() {
            b"error" => (1, entry.val.long() == Some(4)),
            b"size" => (2, entry.val.is_long()),
            b"name" => (4, entry.val.is_string()),
            b"tmp_name" => (8, entry.val.is_string()),
            b"type" => (16, entry.val.is_string()),
            b"full_path" => (0, entry.val.is_string()),
            _ => return false,
        };
        if !valid {
            return false;
        }
        seen |= field;
    }
    seen == 31
}

// A mixed batch must run the normal hooks from the beginning. Only bind
// both array_keys sites after proving that each row would reach them.
#[php_function]
pub fn symfony_rust_empty_uploads(files: &ZendHashTable) -> PhpResult<Zval> {
    if files.is_empty()
        || !files.iter().all(|(_, value)| missing_upload(value))
        || !super::internal::normal_executor()
        || FileSite::current() != Some(FileSite::Constructor)
        || !super::BuiltinSite::FileKeys.standard(true)
    {
        return Ok(Zval::null());
    }
    let mut result = Zval::new_array();
    for (key, _) in files.iter() {
        put(&mut result, &key_value(key)?, &Zval::null())?;
    }
    Ok(result)
}

fn uploaded(value: &Zval) -> PhpResult<bool> {
    if !value.dereference().is_object() {
        return Ok(false);
    }
    Ok(builtin(
        "is_a",
        vec![
            value,
            &"Symfony\\Component\\HttpFoundation\\File\\UploadedFile",
        ],
    )?
    .coerce_to_bool())
}

fn file_keys(file: &Zval, calls: &ZendHashTable) -> PhpResult<bool> {
    if super::BuiltinSite::FileKeys.bound() && FileSite::current() == Some(FileSite::Conversion) {
        return Ok(exact_keys(array(file)?));
    }
    let keys = owned_reference(copy(&cb(calls, "keys", vec![file])?))?;
    builtin("sort", vec![&keys])?;
    let keys = array(&keys)?;
    Ok(keys.len() == FILE_KEYS.len()
        && keys
            .iter()
            .zip(FILE_KEYS)
            .all(|((_, value), key)| value.str() == Some(key)))
}

#[php_function]
pub fn symfony_rust_file_set(
    bag: &Zval,
    name: &Zval,
    value: &Zval,
    calls: &ZendHashTable,
) -> PhpResult {
    let value = copy(value);
    if !value.is_array() && !uploaded(&value)? {
        if let Some(invalid) = calls.get("invalid")
            && super::internal::call_closure(invalid, [])?.is_some()
        {
            return Ok(());
        }
        cb(calls, "invalid", vec![])?;
        return Ok(());
    }
    let converted = bag.call_method("convertFileInformation", vec![&value])?;
    cb(calls, "assign", vec![name, &converted])?;
    Ok(())
}

#[php_function]
pub fn symfony_rust_file_convert(
    bag: &Zval,
    file: &Zval,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    if uploaded(file)? {
        return Ok(copy(file));
    }
    let file = copy(&bag.call_method("fixPhpFilesArray", vec![file])?);
    if file_keys(&file, calls)? {
        let error = crate::subscriber::read(&file, text("error")?, false)?;
        return if error.long() == Some(4) {
            Ok(Zval::null())
        } else {
            cb(calls, "create", vec![&file])
        };
    }
    let mut result = Zval::new_array();
    for (key, value) in array(&file)?.iter() {
        let value = copy(value);
        let converted = if uploaded(&value)? || value.is_array() {
            bag.call_method("convertFileInformation", vec![&value])?
        } else {
            value
        };
        put(&mut result, &key_value(key)?, &converted)?;
    }
    if builtin("array_is_list", vec![&result])?.coerce_to_bool() {
        return builtin("array_filter", vec![&result]);
    }
    Ok(result)
}

#[php_function]
pub fn symfony_rust_file_fix(bag: &Zval, data: &Zval, calls: &ZendHashTable) -> PhpResult<Zval> {
    if !file_keys(data, calls)? || !cb(calls, "isset_name", vec![])?.coerce_to_bool() {
        return Ok(copy(data));
    }
    if !copy(&cb(calls, "names", vec![])?).is_array() {
        return Ok(copy(data));
    }
    let names = copy(&cb(calls, "names", vec![])?);
    let mut files = Zval::new_array();
    let mut name = Zval::null();
    for (key, value) in array(&names)?.iter() {
        drop(std::mem::replace(&mut name, copy(value)));
        pending_exception()?;
        let key = key_value(key)?;
        let mut row = cb(calls, "row", vec![&key, &name])?;
        if cb(calls, "has_path", vec![&key])?.coerce_to_bool() {
            let path = cb(calls, "path", vec![&key])?;
            put(&mut row, &text("full_path")?, &path)?;
        }
        let fixed = bag.call_method("fixPhpFilesArray", vec![&row])?;
        put(&mut files, &key, &fixed)?;
    }
    drop(name);
    pending_exception()?;
    Ok(files)
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_empty_uploads))
        .function(wrap_function!(symfony_rust_file_set))
        .function(wrap_function!(symfony_rust_file_convert))
        .function(wrap_function!(symfony_rust_file_fix))
}

#[cfg(test)]
mod tests {
    use super::FileSite;

    #[test]
    fn only_the_file_constructor_can_take_the_empty_upload_path() {
        let bag = br"Symfony\Component\HttpFoundation\FileBag";
        assert_eq!(
            Some(FileSite::Constructor),
            FileSite::resolve(bag, b"__construct")
        );
        for name in [b"convertFileInformation".as_slice(), b"fixPhpFilesArray"] {
            assert_eq!(Some(FileSite::Conversion), FileSite::resolve(bag, name));
        }
        assert_eq!(None, FileSite::resolve(bag, b"replace"));
        assert_eq!(None, FileSite::resolve(br"App\FileBag", b"__construct"));
    }
}
