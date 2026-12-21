# Katalog błędów `prototypowanie/pay-szybkawycena-pl`

| Kod HTTP | Znaczenie | Działanie |
| --- | --- | --- |
| `401` Auth | Niezalogowany dostęp do kanału `pay.szybkawycena.pl` | Zaloguj się przez `/api.php?op=auth/login` (PersonAuth) |
| `403` CSRF | Brak nagłówka `X-Pay-Channel: 1` lub niezgodny `X-CSRF` | Odśwież sesję kanału |
| `502` Router | Router `api.prototypowanie.pl` niedostępny lub brak sekretu HMAC | Kanał działa w lokalnym trybie fallback geo-routingu; sprawdź `channel_secret` |
