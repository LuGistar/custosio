# Outgoing connections and privacy

This fork sends **no usage statistics or other telemetry** to its maintainers or to the original project. The usage
statistics collection of Akeeba Panopticon has been removed; upgrading deletes its task and stored values.

The program does connect to other systems to do its work. Every connection tells the destination at least the IP address
of the sender and the time. The list below is based on the source code; libraries and Docker base images may make
connections of their own which have not been examined.

## Made by your Custosio server

| Destination | When and what is sent | Default, and how to switch it off |
|---|---|---|
| `updates.luluksa.de` | Looking for new versions of this program. No data about your installation | On. Switch off: "Update channel" (`update_channel`) = off |
| The download address named in the signed update information (GitHub) | Installing an update of this program | Only when you start the update |
| Your managed Joomla and WordPress sites (connector API, Joomla update extraction script) | All site management. API tokens, HTTP authentication, commands, packages | For each site you add; disable or remove the site |
| Your managed sites (HTTP, TLS port) | Uptime monitoring; certificate check | Uptime monitoring is off by default; the certificate check has no option |
| The front page of a managed site and the icon address it names, which may be on another host | Fetching the site icon | On, no option |
| WHOIS servers of the domain registries | Domain expiration. Sends **the domain names of your sites** | On; "Look up domain registrations" (`whois_lookups`) |
| `endoflife.date` | PHP and WordPress support dates | On; "Look up PHP and WordPress support dates" (`eol_lookups`) |
| `api.pwnedpasswords.com` | Setting a password. Sends the first 5 characters of the SHA-1 hash of the password | On; `password_hibp` |
| Your mail server | Notifications and reports, including site names and addresses | E-mail is off by default |
| Push service of the browser vendor | Web push notifications (encrypted) | Only after a user subscribes |
| `checkip.amazonaws.com` | The CLI command `site:security:unblock` without an IP address | Pass the IP address as an argument |
| hCaptcha or Google reCAPTCHA | Verifying a captcha | Off; the default captcha (ALTCHA) is local |
| Your Redis or Memcached server | Cache contents | Off; the default cache is on disk |

## Made by the browser of your users

| Destination | When | Default |
|---|---|---|
| `www.gravatar.com` | Avatars; sends a hash of the e-mail address | Off (`avatars`) |
| hCaptcha or Google reCAPTCHA scripts | Pages with such a captcha | Off |
| Documentation and project links | Only when clicked | |

## Made by your managed Joomla sites (connector)

Triggered by your Custosio server, a site connects to the update servers configured in Joomla, to the download
addresses of the Joomla and extension packages, to an address you give when installing an extension by URL, and, only if
you configure one, to a source of core file checksums. A connector package built with an update feed also gets its own
updates from `updates.luluksa.de` through Joomla.

## Installing and building from source

Composer, npm, Docker registries and the downloads made while building Docker images are contacted by those tools. With
install scripts enabled, the TinyMCE language packs are downloaded from `download.tiny.cloud`.

## Security contact

See [the security policy](.github/SECURITY.md).
