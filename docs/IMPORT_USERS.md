# Importing the existing Supabase accounts

The CSV export of `profiles` has no login data. The login accounts live in Supabase `auth.users`.
This brings them over so every member keeps the same email and password.

1. In the Supabase SQL Editor run this and raise the result **Limit** above the number of members (for example 1000):

```sql
select id, email, encrypted_password, email_confirmed_at, created_at
from auth.users
order by created_at;
```

2. Download the result as CSV and save it as `storage/app/import/auth_users_rows.csv`.
   The file holds password hashes: keep it on your computer only, never upload or commit it, and delete it after the import.
   (`storage/app/import` is ignored by git.)

3. Import (profiles must already be imported):

```bash
php artisan rishtahub:import-users
```

It prints how many were imported and why others were skipped. Safe to run again.
Accounts without a profile row (for example the old admin) are skipped; add `--include-orphans` to bring them as normal
users, then make them admins with `php artisan rishtahub:make-admin <email>`.

Members whose email was never confirmed on Supabase still have to confirm it (use `POST /auth/email/resend`).
Supabase accounts that only signed in with Google or another provider have no password and are skipped.
