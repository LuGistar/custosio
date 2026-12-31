# AGENTS.md: Custosio

Custosio is an independent fork of Akeeba Panopticon. `AGENTS.upstream.md` preserves the guidance of the original
project unchanged. It describes the code and its conventions; follow it for those. Its build and publish instructions
and its links to the original infrastructure no longer apply.

- Build and verify packages as described in `docs/fork/15_FORK_BUILD.md`; releases follow `docs/fork/29_RELEASE_HOWTO.md`.
- Tests: `tests/TESTING.md`. Run them only in a throw-away environment, never against a production configuration.
- Do not weaken tests or checks to make them pass.
- Report security problems privately (`.github/SECURITY.md`). Never describe unfixed problems in files or commit
  messages.
