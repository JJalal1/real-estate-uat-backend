# Infrastructure billing read contract

Draft additive API. Prefix `/api/admin/infrastructure`. Disabled by default.

Every read needs the existing authenticated **web cookie**, active account plus `infrastructure.billing.read`, or the separately verified short-lived infrastructure-read session. Bearer access (including owners on native clients) is denied. This feature does not alter the native support APIs. Responses and receipts are `private, no-store`.

| Method | Path | Contract |
|---|---|---|
| GET | `/` | `data.items` providers, separate-currency `data.totals`, source freshness/status, and `data.overview` cards and charts |
| GET | `/providers/{key}` | cached records, optional `kind` (including `documents`), `meta` pagination, cost totals, series and `series_truncated` |
| GET | `/records` | cached `kind=service/subscription/usage/cost/invoice/payment/documents`, with provider identity |
| GET | `/series` | daily series separated by kind/service/currency/unit; explicit truncation |
| GET | `/providers/{key}/records/{id}` | same-provider record and explicitly linked subscription records |
| GET | `/providers/{key}/records/{id}/receipt` | private approved PDF/JPEG/PNG bytes, integrity checked; no storage URL |
| POST | `/access/accept` | one-use invitation + independently verified signed IAP subject; sets HttpOnly cookie, returns no bearer |

Filters: `from`, `until` (`YYYY-MM-DD`, maximum 366-day difference), `environment=all/doha/frankfurt/shared`, `platform=all/web/android/ios/shared`, exact `service`, `page`. Dates are inclusive. Data retains source currency, unit, source update time, and attribution. Platform filters include only explicitly attributed records; shared records appear under shared/all, not under every client.

Provider keys: `cloudflare`, `google-cloud`, `firebase`, `google-maps`, `gemini`, `render`, `supabase`. `cost`, `credit`, `invoice_due`, `paid`, `quantity` are independent nullable decimal strings. A known zero is `"0.00000000"`; missing data is `null`. Payment cannot be inferred from subscription state. Firebase/Maps/Gemini child providers cannot import cost/paid lines into the Google total again; their source project remains attached to the Google billing line. Official receipt attachment requires operator import and never accepts a provider-supplied arbitrary fetch URL.

`data.overview` uses the same filters as the provider list. It returns daily cost aggregates, the five highest service costs per currency, nullable invoice-due and confirmed-payment totals per currency, and the latest recorded payment in scope. Costs and applied credits remain in `data.totals`. Each measure reads its own record kind from the billing cache.

Operator commands:

```text
php artisan doha:prepare-staff
php artisan doha:prepare-staff --apply --confirm-database=aqer_yemen
php artisan infrastructure:sync --provider=cloudflare --from=YYYY-MM-DD --until=YYYY-MM-DD
php artisan infrastructure:import --help
php artisan infrastructure:invitation --help
```

Staff JSON is private stdin only, maximum five records, using current role relations and internal placeholder-email convention. Dry-run is default. Never put real input in this document, migrations, fixtures, GitHub, command arguments or screenshots. Conflicting records remain unmodified. Invitation secret is a separate protected local file, never an argument, URL or API response. Owner claim cannot transfer an existing owner.

Data model: `infrastructure_providers`, `infrastructure_records`, `infrastructure_sync_runs`, `infrastructure_invitations`, `infrastructure_read_sessions`. Canonical billing uniqueness is `(provider_id, kind, external_id)`; source IDs must include the source line/period where appropriate. Reconciliation serializes a provider and ignores older snapshots. Cache consumers do not call third-party providers. Source adapters make bounded calls only to fixed official hosts without redirects, log safe status codes only, and preserve unknown values.

`AQARI_INFRASTRUCTURE_SYNC_ENABLED=false` is mandatory until the existing job identity, SQL projections and narrow provider IAM/secret references are reviewed. No deployment or permission grant is implied by this contract.
