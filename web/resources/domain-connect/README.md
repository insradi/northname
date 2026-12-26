# Domain Connect

`template.schema.json` is a verbatim copy of `template.schema` from the Domain Connect specification repository
(https://github.com/Domain-Connect/spec), which is dedicated to the public domain under CC0 1.0. Fetched 2026-09-28,
SHA-256 `465ba59eed4bab9151f6b81420b3ec49a75b019a5264d384c2c862e94e9d77dd`.

It validates Domain Connect templates when staff import them (Admin → DNS → Domain Connect templates), and every
built-in template in `resources/dns-templates` must pass it too.

The templates themselves (https://github.com/Domain-Connect/Templates) carry no licence, so none are copied into
this repository: staff import the ones they review, one at a time, into the database.
