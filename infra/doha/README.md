# Doha infrastructure handoff

`approved-config.json` records the owner-approved sizes and current launch guards. `readiness-evidence.json` is an allowlisted receipt from the December 10 metadata checks. It contains no secret payload, personal email, database URL, IP allowlist, task body or user data.

These files describe existing resources; they are not an apply/create/deploy plan. Reuse the named resources. No automatic SQL start, migration, task creation, queue resume, traffic switch or deployment is authorized by this directory.

The independent changes already applied are the paused empty Doha Tasks queue with queue-scoped enqueue permission, the owner notification channel, API/SQL alert policies, and the USD 250 project-only monthly alert budget. Main SQL settings and all Run service templates/routing/IAM were compared before and after and remained identical. SQL test storage and its retained backup remain in place.

Pro owns Laravel, the mobile apps and schema/API contracts, and leads software integration. Work owns the website files. Codex owns infrastructure, build, signing, binding and later migration. The software snapshot is `29edbbe960fe1a1ab6e288afb1625c440d9976a4`; Codex's separate cloud branch is `work/doha-cloud-readiness-20261210`. See `docs/DOHA_FILE_OWNERSHIP_AR.md` and `docs/DOHA_CLOUD_READINESS_20261210_AR.md`.

Before integration, Pro supplies a reviewed release SHA, migration/RLS and connection requirements, session/CORS contract, registered app IDs/signing requirements, provider secret names, and the Tasks HTTP/OIDC/idempotency contract. Codex then builds that full source and binds the existing cloud resources in a separately approved step. The synthetic comparison overlay image must never be promoted as a production image.

The existing GitHub WIF provider trusts the explicitly scoped old verification ref and workflow. Its service account publishes only handset-test revisions, with the protected `doha-staging` environment. Do not widen it to arbitrary refs, project-wide Run admin, static keys, or production publication. Coordinate an explicit integration ref before changing its trust condition.

Gzip/cloud performance, provider/device acceptance and final migration are deferred. Keep `aqer-doha-load-pg` stopped/NEVER, the Tasks queue paused, Scheduler paused, worker count zero and acceptance min zero. The USD 250 budget is alerts-only and has no automatic spending cap or resource shutdown action.
