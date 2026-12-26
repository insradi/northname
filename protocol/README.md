# The messages between the app and the .fi worker

JSON schemas, one for each message. What they mean, how they are signed and what happens when an answer gets lost:
[docs/node-protocol.md](../docs/node-protocol.md).

Both sides are tested against these files, so a message changes here first. `commands.schema.json` has the registry's commands; its names are the
methods of `App\Registry\RegistryBackend`.
