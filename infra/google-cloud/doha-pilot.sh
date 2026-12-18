#!/usr/bin/env bash
set -euo pipefail

usage() {
  cat <<'HELP'
Usage: bash infra/google-cloud/doha-pilot.sh PROJECT_ID deploy|measure|stop

Run in Google Cloud Shell as an authorized operator of the dedicated Doha UAT
project. The project must already exist and have billing linked. Deploy
creates billed resources and loads synthetic data. Stop pauses Cloud SQL
compute while retaining the database, disk, backups, and other resources.
HELP
}

project="${1:-}"
operation="${2:-}"
if [[ ! "$project" =~ ^[a-z][a-z0-9-]{4,20}-doha-uat$ || ! "$operation" =~ ^(deploy|measure|stop)$ ]]; then
  usage
  exit 2
fi

repo_dir="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)"
region=me-central1
service=aqer-doha-uat
instance=aqer-doha-postgres
job=aqer-doha-bootstrap
bucket="${project}-aqer-capacity"
registry=aqer-doha
account="aqer-doha-runtime@${project}.iam.gserviceaccount.com"
db_password_secret=aqer-doha-capacity-db-password
app_key_secret=aqer-doha-capacity-app-key

gcp() {
  gcloud --quiet --project="$project" "$@"
}

if [[ "$operation" == stop ]]; then
  exec gcloud --quiet --project="$project" sql instances patch "$instance" --activation-policy=NEVER
fi

if [[ "$operation" == measure ]]; then
  # Only the authenticated Cloud Run proxy can supply this loopback origin.
  # Refuse an already occupied port so the test cannot hit a different service.
  if ss -H -ltn 'sport = :8098' | grep -q .; then
    echo 'Local port 8098 is in use.' >&2
    exit 1
  fi
  proxy_log="$(mktemp)"
  gcp run services proxy "$service" --region "$region" --port=8098 >"$proxy_log" 2>&1 &
  proxy_pid=$!
  trap 'kill "$proxy_pid" 2>/dev/null || true; rm -f "$proxy_log"' EXIT
  if ! curl --silent --fail --max-time 60 --retry 10 --retry-connrefused --retry-delay 2 http://127.0.0.1:8098/api/health >/dev/null; then
    echo 'The authenticated Cloud Run test endpoint did not become healthy.' >&2
    exit 1
  fi
  python3 -B "$repo_dir/scripts/probe_doha_capacity.py" --output "$PWD/doha-cloud-capacity.json"
  exit
fi

[[ -z "$(git -C "$repo_dir" status --porcelain --untracked-files=no)" ]] || {
  echo 'The deployment needs a clean, committed source checkout.' >&2
  exit 1
}
revision="$(git -C "$repo_dir" rev-parse HEAD)"
project_number="$(gcp projects describe "$project" --format='value(projectNumber)')"
[[ "$project_number" =~ ^[0-9]+$ ]] || exit 1
billing="$(gcp billing projects describe "$project" --format='value(billingEnabled)')"
if [[ "${billing,,}" != true ]]; then
  echo 'Link billing to the dedicated test project before deploying.' >&2
  exit 1
fi

gcp services enable run.googleapis.com sqladmin.googleapis.com   artifactregistry.googleapis.com secretmanager.googleapis.com storage.googleapis.com

if ! gcp iam service-accounts describe "$account" >/dev/null 2>&1; then
  gcp iam service-accounts create aqer-doha-runtime --display-name='Aqer Doha test runtime'
fi
gcp projects add-iam-policy-binding "$project" --member="serviceAccount:$account"   --role=roles/cloudsql.client --condition=None >/dev/null

if ! gcp storage buckets describe "gs://$bucket" >/dev/null 2>&1; then
  gcp storage buckets create "gs://$bucket" --location="$region"     --uniform-bucket-level-access --public-access-prevention
fi
gcp storage buckets add-iam-policy-binding "gs://$bucket"   --member="serviceAccount:$account" --role=roles/storage.objectUser >/dev/null

if ! gcp artifacts repositories describe "$registry" --location="$region" >/dev/null 2>&1; then
  gcp artifacts repositories create "$registry" --location="$region" --repository-format=docker
fi

if ! gcp secrets describe "$app_key_secret" >/dev/null 2>&1; then
  { printf 'base64:'; openssl rand -base64 32 | tr -d '\n'; } |
    gcp secrets create "$app_key_secret" --replication-policy=automatic --data-file=-
fi
if ! gcp secrets describe "$db_password_secret" >/dev/null 2>&1; then
  openssl rand -hex 32 | tr -d '\n' |
    gcp secrets create "$db_password_secret" --replication-policy=automatic --data-file=-
fi
for secret in "$app_key_secret" "$db_password_secret"; do
  gcp secrets add-iam-policy-binding "$secret"     --member="serviceAccount:$account" --role=roles/secretmanager.secretAccessor >/dev/null
done

if ! gcp sql instances describe "$instance" >/dev/null 2>&1; then
  gcp sql instances create "$instance" --region="$region"     --database-version=POSTGRES_17 --edition=ENTERPRISE --cpu=1 --memory=3840MiB     --storage-size=10GB --storage-type=SSD --storage-auto-increase-limit=20GB     --availability-type=zonal --backup-start-time=00:00 --retained-backups-count=7     --enable-point-in-time-recovery --assign-ip --connector-enforcement=REQUIRED     --deletion-protection --insights-config-query-insights-enabled
else
  [[ "$(gcp sql instances describe "$instance" --format='value(region)')" == "$region" ]] || exit 1
  if [[ "$(gcp sql instances describe "$instance" --format='value(settings.activationPolicy)')" == NEVER ]]; then
    gcp sql instances patch "$instance" --activation-policy=ALWAYS
  fi
fi

if ! gcp sql databases describe aqer_capacity --instance="$instance" >/dev/null 2>&1; then
  gcp sql databases create aqer_capacity --instance="$instance"
fi
if [[ "$(gcp sql users list --instance="$instance" --filter='name=aqer_capacity' --format='value(name)')" != aqer_capacity ]]; then
  db_password="$(gcp secrets versions access latest --secret="$db_password_secret")"
  if [[ ! "$db_password" =~ ^[a-f0-9]{64}$ ]]; then
    echo 'Unexpected generated database credential format.' >&2
    exit 1
  fi
  gcp sql users create aqer_capacity --instance="$instance" --password="$db_password"
  unset db_password
fi

registry_host="$region-docker.pkg.dev"
image="$registry_host/$project/$registry/backend:$revision"
gcp auth configure-docker "$registry_host"
docker buildx build --platform linux/amd64 --push --tag "$image"   -f "$repo_dir/backend-api-runtime/Dockerfile.uat" "$repo_dir/backend-api-runtime"
image_digest="$(gcp artifacts docker images describe "$image" --format='value(image_summary.digest)')"
[[ "$image_digest" =~ ^sha256:[a-f0-9]{64}$ ]] || exit 1
image="${image%:*}@$image_digest"

connection="$project:$region:$instance"
url="https://$service-$project_number.$region.run.app"
environment="^@^APP_ENV=staging@APP_DEBUG=false@APP_URL=$url@DB_CONNECTION=pgsql@DB_HOST=/cloudsql/$connection@DB_DATABASE=aqer_capacity@DB_USERNAME=aqer_capacity@DB_SEARCH_PATH=public,extensions@CACHE_STORE=database@SESSION_DRIVER=database@QUEUE_CONNECTION=database@MAIL_MAILER=array@LOG_CHANNEL=stderr@UAT_CLOUD_STORAGE_ENABLED=true@UAT_STORAGE_PROVIDER=gcs@GCS_BUCKET=$bucket@UAT_RUN_MIGRATIONS=false@UAT_TEST_OTP_ENABLED=false@AQER_DOHA_CAPACITY=true"
secrets="APP_KEY=$app_key_secret:latest,DB_PASSWORD=$db_password_secret:latest"
common=(--image="$image" --region="$region" --service-account="$account"
  --set-cloudsql-instances="$connection" --set-env-vars="$environment" --set-secrets="$secrets")

gcp run jobs deploy "$job" "${common[@]}" --cpu=1 --memory=1Gi   --tasks=1 --max-retries=0 --task-timeout=8m --command=php   --args=artisan,uat:doha-capacity --execute-now --wait
gcp run deploy "$service" "${common[@]}" --no-allow-unauthenticated --invoker-iam-check   --execution-environment=gen2 --cpu=1 --memory=1Gi --port=8080   --concurrency=8 --min-instances=0 --max-instances=2 --timeout=60   --startup-probe='httpGet.path=/api/health,httpGet.port=8080,timeoutSeconds=3,periodSeconds=5,failureThreshold=15'
gcp run services describe "$service" --region="$region" --format='value(status.url)'
