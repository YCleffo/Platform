# API Communication

[Русский](README.md) · English

There is no public HTTP API in Communication yet. Domain modules place events into a queue through application services, and the console handler processes them.

In the useful load context of the locale, the common BCP 47 contract (`ru-RU`, `en-US`) is used. For compatibility, obsolete values `ru` and `en` are normalized.
