# onitok-com/pay (`https://pay.onitok.com/`)

Niezależny, neutralny względem operatora **Portal Płatności Onitok** (hosted checkout, protokół HMAC-SHA256 dla `user.onitok.com`, B2B Proforma, tryb Sandbox testowy oraz fail-closed adaptery Stripe / Przelewy24 / PayU / Tpay z weryfikacją podpisu webhooków na raw body).

## Funkcje

- **Separacja od portalu klienta i strony ofertowej** (`wellmanifest/saas-lifecycle`).
- **Protokół merchant HMAC-SHA256** (`X-Merchant-Id`, `X-Pay-Timestamp`, `X-Pay-Signature`) dla `sessions/create`, `sessions/status` oraz podpisanych webhooków zwrotnych w SQLite outbox (`payment.status_changed`, `payment.paid`, `payment.awaiting_transfer`).
- **Fail-closed PSP adapters:** Stripe Checkout (`api.php?op=webhook/stripe`), Przelewy24 (`SHA-384`), PayU, Tpay — odrzucają transakcję (`HTTP 422`), dopóki klucze nie zostaną wpisane w prywatnym `/var/www/vhosts/onitok.com/onitok-pay-private/pay.config.php` (`0600`).
- **B2B Proforma + Sandbox testowy (`is_live = 0`)** gotowe od razu do testów i zamówień B2B.

## Testy i wdrożenie

```bash
make validate   # walidacja ssot/project.ssot.json oraz PHP syntax
make test       # test jednostkowy + HTTP + podpisane webhooki w piaskownicy
make publish    # deploy rsync + PHP 8.3 lint + live HTTPS check na pay.onitok.com
```

## Dokumentacja i standardy

- [Spis dokumentacji (`docs/README.md`)](docs/README.md)
- [Katalog błędów (`errors/README.md`)](errors/README.md)
- [SSOT projektu (`ssot/project.ssot.json`)](ssot/project.ssot.json)
- [Wytyczne dla agentów (`AGENTS.md`)](AGENTS.md)
