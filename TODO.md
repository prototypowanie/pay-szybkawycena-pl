# AGENTS.md — prototypowanie/pay-szybkawycena-pl

Follow `/home/tom/github/AGENTS.md` and `.governance/manifest.json`.
- Authentication via PersonAuth (`pay-szybkawycena-pl`) is mandatory (`HTTP 401` when unauthenticated).
- Keep channel HMAC secrets strictly outside Git in `/var/www/vhosts/szybkawycena.pl/pay-szybkawycena-pl-private/channel.config.php`.
- Run `make test` and `wellman check` before claiming done.

## Required payment channel rules

Read these repository rules before any implementation. They apply to all payment channel work, including Plesk deployment and local testing. The original instructions above come from the committed AGENTS.md at 568ca74b7d40e20dca220a42433415e4ff1a369a.


# Work queue

Existing work is tracked in Planfile.
