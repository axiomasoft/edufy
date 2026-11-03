# Messenger transcript integration

This Composer library belongs to the Messenger module. Ordinary Community does
not require or autoload it. Install `edufy/messenger-transcript` and all of its
declared dependencies in the chosen composition before registering its providers.
There is no automatic Laravel provider discovery or production activation.

The existing `tools/profiles/chatom-transcript/run.py` explicitly installs the
library through a path repository, with an isolated lock and Composer mirrors.
Its Chatom version alias and AgenTools pins remain specific to that profile.
`MessengerTranscriptServiceProvider` binds current member and reference authority;
text and cleanup additionally require their explicit settings/resolvers and flags.
Installation alone grants no assistant access, text execution or cleanup authority.

Every file in `src/` is production code in the installed optional composition and
must be analysed there. Ordinary Community isolation and optional full source
analysis are separate mandatory checks. Namespace continuity preserves existing
host entrypoints; the optional PSR-4 prefix falls back to ordinary Messenger for
its native Chatom adapters.
