# Connector updates and Joomla checksums

The signature chain of [28_UPDATE_TRUST.md](28_UPDATE_TRUST.md) protects the central application. It does **not**
protect the Joomla update feed of Custosio Connect.

## Connector updates in the beta

The beta connector package uses the fork's own Joomla update server (`updates.luluksa.de`). Joomla shows and installs
the update like any other extension update. Joomla checks checksums, but no publisher signature.

**Remaining risk:** whoever takes over the update host or its domain could offer harmful packages to every site which
uses the feed. This applies to the feed of any third-party extension. Do not install extension updates of the beta
automatically. You can also install the connector by hand from the release page.

## Planned for the stable release (not implemented)

The central application is meant to download the connector, verify it with the same signature chain as its own
updates, check the SHA-256 again before sending it, and install it on a site on request of an authorised user. The
stable connector package is then meant to drop its own update server.

## Joomla core checksums

There is no default checksum source, see [23_CHECKSUMS.md](23_CHECKSUMS.md). The list of a source you configure is
not signed: a compromised source can hide changes or raise false alarms, but cannot run code.
