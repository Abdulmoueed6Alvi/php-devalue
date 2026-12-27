# Changelog

## 0.1.0 (not released yet)

- First version: `Devalue::stringify()`, `Devalue::parse()` and
  `Devalue::unflatten()` for the devalue 6 format, byte for byte the same as
  devalue 6.0.4.
- Types for every JavaScript value devalue writes (`Js::Undefined`,
  `Js::Hole`, `BigInt`, `JsMap`, `JsSet`, `JsRegExp`, `Url`,
  `UrlSearchParams`, `Boxed`, `NullObject`, `SparseArray`, `TypedArray`,
  `ArrayBuffer`, `Temporal`, `JsDate`, `JsArray`).
- Shared and circular arrays stay shared through PHP references; `assoc`
  mode for plain associative arrays.
- Reducers and revivers for custom types.
