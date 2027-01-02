# axiomasoft/vaulter-ai-collaboration

Live-text owner. For documents edited collaboratively it registers
`text.replace_exact@1` for the `journal` write mode, so AI changes go through
the Vaulter Collaboration journal and reach every connected editor, and it
reads live text with journal markers.

## Installation

```bash
composer require axiomasoft/vaulter-ai-collaboration
```

`Vaulter\Ai\Collaboration\CollaborationAiServiceProvider` is auto-discovered.

## Notes

- Install it next to `axiomasoft/vaulter-ai-documents`.
- Hosts that register providers manually must register
  `CollaborationAiServiceProvider` together with the Vaulter Collaboration
  provider.

## Protected live replacements

Deploy [ancestor precondition v1](patches/vaulter-collaboration-ancestor-v1.patch)
in `vaulter-collaboration` before enabling this adapter on rooms with container
protection. Older hubs reject guarded replacements with `precondition_failed`
even when the path still matches. Rooms without container protection keep the
existing intent format.

The journal fingerprints the block identity and a separate ancestor precondition.
For each node from the document root through the block's parent, the adapter
lists the applicable hidden and read-only attribute names, including absent
ones. The hub checks the SHA-256 digest of the ordered node types and selected
values on the same room copy it edits. A mismatch rejects the command without
writing an update or issuing a receipt.

## Documentation

- [Architecture](../../docs/concepts/architecture.md)
- [Configuration](../../docs/reference/configuration.md)
- [Changelog](CHANGELOG.md)

Proprietary. Part of the [Vaulter AI](../../README.md) monorepo.
