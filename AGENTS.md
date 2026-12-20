# AGENTS.md — onitok-com/pay

Follow `/home/tom/github/AGENTS.md` and `.governance/manifest.json`.
- Keep all payment provider secrets strictly outside this repository (on Plesk: `/var/www/vhosts/onitok.com/onitok-pay-private/pay.config.php` mode `0600`).
- Never silently downgrade a live PSP call to a sandbox URL; unconfigured live PSP adapters must fail closed (`HTTP 422`).
- Run `make validate test` and `wellman check` before claiming done.
