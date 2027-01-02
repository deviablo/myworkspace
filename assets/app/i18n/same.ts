export type Same<T> = { readonly [K in keyof T]: T[K] extends readonly string[] ? readonly [string, string] : string }
