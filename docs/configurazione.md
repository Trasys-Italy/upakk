# Configurazione di un'istanza

## Identità pubblica — `backend/site.php`
Nome progetto, dominio, host per ambiente, prefisso cookie di sessione, nome della directory privata, pattern del nome database per ambiente. Nessun segreto.

## Directory privata (fuori dal webroot)
```
<home>/upakk-private/            0700
<home>/upakk-private/staging/    0700
  config.php                     0600  (da config.example.php)
  app.key                        0600  (32 byte casuali: chiave di cifratura dell'istanza)
  activation.token               0600  (impronta della chiave monouso: la scrive il Core da activation-key.txt, vedi tps/ATTIVAZIONE.md)
```
`<home>` è la home dell'utente che esegue PHP. In alternativa si imposta il percorso completo con la variabile d'ambiente `TWC_PRIVATE_DIR`.

Generare la chiave: `php -r 'file_put_contents("app.key", random_bytes(32));' && chmod 600 app.key`.

## Attivazione
`activation-key.txt` nella cartella principale del sito e stessa chiave in `/backend/`: [tps/ATTIVAZIONE.md](tps/ATTIVAZIONE.md).

## Database
Nome che rispetta `db_name_pattern` (staging: `<account>_upk_stage`). Il codice rifiuta un config di staging che punta al DB di produzione e viceversa.

## PayPal
1. Su developer.paypal.com crea un'app REST in **Sandbox**: `client_id` e `secret` in `config.php`.
2. Aggiungi un webhook verso `https://staging.upakk.com/backend/shop/api.php?action=webhook` con gli eventi `CHECKOUT.ORDER.APPROVED`, `PAYMENT.CAPTURE.COMPLETED`, `PAYMENT.CAPTURE.DENIED`, `PAYMENT.CAPTURE.REFUNDED`, `PAYMENT.CAPTURE.REVERSED`; copia il Webhook ID.
3. Verifica con `/backend/preflight.php` e `/backend/db-check.php`.

## Variabili di build del frontend
Vedi `.env.example`. Sono pubbliche (finiscono nell'HTML): numero WhatsApp Business e link ai profili social.
