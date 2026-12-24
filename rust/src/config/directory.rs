//! Directory walks for DirectoryResource and GlobResource. They visit entries
//! in the order of readdir(), as PHP iterators do. None leaves the walk to PHP,
//! which then reports the error.

use std::ffi::OsStr;
use std::fs::{self, DirEntry, Metadata, ReadDir};
use std::os::unix::ffi::{OsStrExt, OsStringExt};
use std::os::unix::fs::MetadataExt;
use std::path::{Path, PathBuf};

/// Entries with their modification times.
pub(super) type Times = Vec<(Vec<u8>, i64)>;

/// PHP and the system count long paths differently at the limit, which a loop
/// of links reaches. The limit is 1,024 bytes on macOS.
const LONGEST: usize = 1000;

/// Only plain absolute paths. A stream wrapper starts with a scheme.
fn plain(path: &[u8]) -> bool {
    path.len() > 1 && path.starts_with(b"/") && !path.ends_with(b"/") && !path.contains(&0)
}

/// The target of a link, or the entry itself without resolving its path again
/// on systems that support it.
fn target(entry: &DirEntry, path: &Path) -> Option<Metadata> {
    let link = entry.file_type().ok()?.is_symlink();
    if link {
        fs::metadata(path)
    } else {
        entry.metadata()
    }
    .ok()
}

/// Collect the most recent entries, or those as recent as the given time.
/// The first more recent entry ends the walk: it is enough to know that the
/// resource changed. A broken link has no time and is ignored.
pub(super) fn times(
    root: &[u8],
    since: Option<i64>,
    mut keep: impl FnMut(&[u8]) -> Option<bool>,
) -> Option<Times> {
    if !plain(root) {
        return None;
    }
    let root = Path::new(OsStr::from_bytes(root));
    let mut found = Times::new();
    let mut latest = since;
    // True once a newer entry answers the question.
    let mut add = |path: PathBuf, time: i64| {
        if latest.is_some_and(|limit| time < limit) {
            return false;
        }
        if latest != Some(time) {
            found.clear();
            latest = Some(time);
        }
        found.push((path.into_os_string().into_vec(), time));
        since.is_some_and(|limit| time > limit)
    };
    if add(root.to_owned(), fs::metadata(root).ok()?.mtime()) {
        return Some(found);
    }
    let mut pending: Vec<ReadDir> = vec![fs::read_dir(root).ok()?];
    while let Some(directory) = pending.last_mut() {
        let Some(entry) = directory.next() else {
            pending.pop();
            continue;
        };
        let entry = entry.ok()?;
        let path = entry.path();
        if path.as_os_str().len() > LONGEST {
            return None;
        }
        // Links to directories are checked but not followed.
        let descend = entry.file_type().ok()?.is_dir();
        if let Some(target) = target(&entry, &path)
            && (!target.is_file() || keep(entry.file_name().as_bytes())?)
            && add(path.clone(), target.mtime())
        {
            return Some(found);
        }
        if descend {
            pending.push(fs::read_dir(path).ok()?);
        }
    }
    Some(found)
}

/// Collect the visible regular files below a directory, following links.
/// The filter applies to other entries than directories.
pub(super) fn files(
    root: &[u8],
    mut excluded: impl FnMut(&[u8]) -> bool,
    mut keep: impl FnMut(&[u8]) -> Option<bool>,
) -> Option<Vec<Vec<u8>>> {
    // PHP iterators drop one trailing slash.
    let root = root.strip_suffix(b"/").unwrap_or(root);
    if !plain(root) || root.contains(&b'\\') {
        return None;
    }
    let mut found = Vec::new();
    let mut pending = vec![fs::read_dir(OsStr::from_bytes(root)).ok()?];
    while let Some(directory) = pending.last_mut() {
        let Some(entry) = directory.next() else {
            pending.pop();
            continue;
        };
        let entry = entry.ok()?;
        let name = entry.file_name();
        if name.as_bytes().contains(&b'\\') {
            return None;
        }
        if name.as_bytes().starts_with(b".") {
            continue;
        }
        let path = entry.path();
        let bytes = path.as_os_str().as_bytes();
        if bytes.len() > LONGEST {
            return None;
        }
        if excluded(bytes) {
            continue;
        }
        let Some(target) = target(&entry, &path) else {
            continue;
        };
        if target.is_dir() {
            pending.push(fs::read_dir(&path).ok()?);
        } else if keep(bytes)? && target.is_file() {
            found.push(path.into_os_string().into_vec());
        }
    }
    Some(found)
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::time::{Duration, SystemTime};

    struct Tree(PathBuf);

    impl Tree {
        fn new(name: &str) -> Self {
            let root = std::env::temp_dir().join(format!("sf-rust-{name}-{}", std::process::id()));
            fs::create_dir_all(root.join("sub/.hidden")).unwrap();
            for file in ["a.php", "b.txt", "sub/c.php", "sub/.hidden/d.php"] {
                fs::write(root.join(file), "").unwrap();
            }
            std::os::unix::fs::symlink("missing", root.join("broken")).unwrap();
            for path in ["b.txt", "sub/c.php", "a.php", "sub/.hidden/d.php"] {
                age(&root.join(path), 100);
            }
            for path in ["sub/.hidden", "sub", ""] {
                age(&root.join(path), 100);
            }
            Self(root)
        }

        fn bytes(&self) -> &[u8] {
            self.0.as_os_str().as_bytes()
        }

        fn names(&self, paths: impl IntoIterator<Item = Vec<u8>>) -> Vec<String> {
            let mut names: Vec<_> = paths
                .into_iter()
                .map(|p| String::from_utf8(p[self.bytes().len()..].to_vec()).unwrap())
                .collect();
            names.sort();
            names
        }
    }

    impl Drop for Tree {
        fn drop(&mut self) {
            let _ = fs::remove_dir_all(&self.0);
        }
    }

    fn age(path: &Path, seconds: u64) {
        let time = SystemTime::UNIX_EPOCH + Duration::from_secs(seconds);
        fs::File::open(path).unwrap().set_modified(time).unwrap();
    }

    #[test]
    fn recent_entries_are_collected_with_their_directories() {
        let tree = Tree::new("times");
        let all = |_: &[u8]| Some(true);
        let names = |since| {
            tree.names(
                times(tree.bytes(), since, all)
                    .unwrap()
                    .into_iter()
                    .map(|v| v.0),
            )
        };
        assert_eq!(names(None).len(), 7);
        assert_eq!(names(Some(100)).len(), 7);
        assert!(names(Some(101)).is_empty());
        assert_eq!(names(Some(99)), [""]);
        age(&tree.0.join("sub/c.php"), 200);
        assert_eq!(names(None), ["/sub/c.php"]);
        assert_eq!(names(Some(150)), ["/sub/c.php"]);
        let php = |name: &[u8]| Some(name.ends_with(b".txt"));
        assert_eq!(times(tree.bytes(), Some(150), php), Some(vec![]));
        assert_eq!(times(tree.bytes(), None, |_| None), None);
    }

    #[test]
    fn visible_files_are_listed() {
        let tree = Tree::new("files");
        let names = |excluded: &str| {
            let skip = tree.0.join(excluded);
            let php = |path: &[u8]| Some(path.ends_with(b".php"));
            let found = files(tree.bytes(), |p| p == skip.as_os_str().as_bytes(), php);
            tree.names(found.unwrap())
        };
        assert_eq!(names("none"), ["/a.php", "/sub/c.php"]);
        assert_eq!(names("sub"), ["/a.php"]);
    }

    #[test]
    fn a_loop_of_links_stays_in_php() {
        let tree = Tree::new("loop");
        // Reach the limit before the system refuses to follow more links.
        let link = tree.0.join("sub").join("x".repeat(100));
        std::os::unix::fs::symlink(&tree.0, link).unwrap();
        assert_eq!(files(tree.bytes(), |_| false, |_| Some(true)), None);
        // This walk does not follow links.
        assert!(times(tree.bytes(), None, |_| Some(true)).is_some());
    }

    #[test]
    fn other_paths_stay_in_php() {
        for path in [
            "",
            "/",
            "/tmp/",
            "relative",
            "phar:///a",
            "/no/such/directory",
        ] {
            assert_eq!(times(path.as_bytes(), None, |_| Some(true)), None, "{path}");
        }
        assert_eq!(files(b"/tmp//", |_| false, |_| Some(true)), None);
    }
}
