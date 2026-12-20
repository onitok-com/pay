# Katalog błędów `onitok-com/pay`

| Kod / HTTP | Znaczenie | Działanie naprawcze |
| --- | --- | --- |
| `401` / `403` HMAC | Brak lub nieprawidłowy podpis `X-Pay-Signature` / okno czasowe >300s | Sprawdź zgodność `merchant_secret` w `pay.config.php` i `user.config.php` oraz zegar serwera |
| `422` PSP unconfigured | Wybrano operatora (Stripe / P24 / PayU / Tpay) bez wpisanych kluczy API | Uzupełnij klucze operatora w `/var/www/vhosts/onitok.com/onitok-pay-private/pay.config.php` |
| `403` PSP webhook | Niepoprawny podpis `Stripe-Signature` lub `P24 sign` | Zweryfikuj `webhook_secret` / `crc` w `pay.config.php` |
| `409` amount mismatch | Niezgodna kwota lub waluta w ponowionym `sessions/create` lub webhooku | Zweryfikuj kwoty w groszach po stronie sklepu i operatora |
| `422` host rejected | Niedozwolony host w `return_url` / `webhook_url` | Dodaj docelowy host do `allowed_return_hosts` w `pay.config.php` |
