# AGENTS.md — prototypowanie/pay-szybkawycena-pl

Follow `/home/tom/github/AGENTS.md` and `.governance/manifest.json`.
- Authentication via PersonAuth (`pay-szybkawycena-pl`) is mandatory (`HTTP 401` when unauthenticated).
- Keep channel HMAC secrets strictly outside Git in `/var/www/vhosts/szybkawycena.pl/pay-szybkawycena-pl-private/channel.config.php`.
- Run `make test` and `wellman check` before claiming done.
