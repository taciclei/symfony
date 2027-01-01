//! The parameters of a generated URL.

use std::fmt::Display;

/// The names and the values of the parameters of a URL: a pair, an array of
/// pairs, or a tuple of pairs if their values have different types. `()` is for
/// a URL without parameters.
///
/// ```
/// # fn urls(urls: &symfony_app::Router) -> Result<(), symfony_app::Error> {
/// urls.generate("product", ("id", 7))?;
/// urls.generate("products", (("page", 2), ("sort", "name")))?;
/// # Ok(())
/// # }
/// ```
pub trait UrlParameters {
    fn each<'a>(&'a self, add: &mut dyn FnMut(&'a str, &'a dyn Display));
}

impl UrlParameters for () {
    fn each<'a>(&'a self, _: &mut dyn FnMut(&'a str, &'a dyn Display)) {}
}

impl<T: Display> UrlParameters for (&str, T) {
    fn each<'a>(&'a self, add: &mut dyn FnMut(&'a str, &'a dyn Display)) {
        add(self.0, &self.1);
    }
}

impl<T: Display> UrlParameters for [(&str, T)] {
    fn each<'a>(&'a self, add: &mut dyn FnMut(&'a str, &'a dyn Display)) {
        for (name, value) in self {
            add(name, value);
        }
    }
}

impl<T: Display, const SIZE: usize> UrlParameters for [(&str, T); SIZE] {
    fn each<'a>(&'a self, add: &mut dyn FnMut(&'a str, &'a dyn Display)) {
        self.as_slice().each(add);
    }
}

impl<T: UrlParameters + ?Sized> UrlParameters for &T {
    fn each<'a>(&'a self, add: &mut dyn FnMut(&'a str, &'a dyn Display)) {
        (**self).each(add);
    }
}

macro_rules! tuples {
    ($(($($name:ident),*))*) => {$(
        #[allow(non_snake_case)]
        impl<$($name: Display),*> UrlParameters for ($((&str, $name),)*) {
            fn each<'a>(&'a self, add: &mut dyn FnMut(&'a str, &'a dyn Display)) {
                let ($($name,)*) = self;
                $(add($name.0, &$name.1);)*
            }
        }
    )*};
}

tuples!((A)(A, B)(A, B, C)(A, B, C, D)(A, B, C, D, E)(
    A, B, C, D, E, F
)(A, B, C, D, E, F, G)(A, B, C, D, E, F, G, H));
