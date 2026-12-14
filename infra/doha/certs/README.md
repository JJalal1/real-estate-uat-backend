# Supabase database trust anchor

Public Supabase Root 2021 CA, reused from the owner's existing migration tools.
It is a public certificate, without any private key or project credential.

DER SHA-256: `807025ad50d4ed219d2c9c7d299c004f824eb00cf7f65afef607d07b72e6cafa`.
Valid from 2021-04-28 to 2031-04-26. Both the test and container build verify the
fingerprint. The read-only snapshot process uses this trust anchor explicitly;
`sslmode=verify-full` and hostname verification stay enabled. No machine-wide
trust store or live source SSL setting is changed.

[Supabase's official certificate instructions](https://supabase.com/docs/guides/platform/ssl-enforcement)
and [psql connection guide](https://supabase.com/docs/guides/database/psql).
