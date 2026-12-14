# Backup restore test checklist

Run this on a spare database, never on the live one. It tests that a backup can really be restored. Nothing here changes hosting.

1. Take a fresh backup from the control panel (database dump, and a copy of `storage/` and `.env`).
2. Create an empty spare database and user. Import the dump into it.
3. Point a spare copy of the app (a copy of the release zip) at the spare database with its own `.env`. Keep the same `APP_KEY`, or stored integration secrets cannot be decrypted.
4. Run `php artisan ops:verify-restore`. Every line must say `ok`. It only reads.
5. Sign in as an owner. Check: branch list, today's sales, one old receipt, stock levels, one payroll run.
6. Record the date, backup age, time taken and result in the decision log. A restore never tested is not a backup.

Decided: test before every big update, run by Claude on a spare test database (never on live hosting). The owner supplies a real backup file from the control panel. Backup retention follows what the hosting plan keeps.
