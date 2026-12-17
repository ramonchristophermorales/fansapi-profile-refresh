#!/usr/bin/env bash
# Real SIGKILL between the data commit and the queue acknowledgement.
# A lock on refresh_attempts stalls the job right after it has written the profile.
set -euo pipefail
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")/.."
sql() { docker compose exec -T postgres psql -U fansapi -d fansapi -tAc "$1"; }
say() { echo "[$(date +%T)] $*"; }
state() {
  say "profile: $(sql "select likes||' likes, revision '||revision from profiles where username='crash-test'")"
  say "attempt rows: $(sql "select coalesce(string_agg(outcome||' (queue attempt '||queue_attempt||')', ', ' order by id),'none') from refresh_attempts where profile_id=(select id from profiles where username='crash-test')")"
  say "queue crash: reserved=$(docker compose exec -T redis redis-cli zcard "$PREFIX"queues:crash:reserved | tr -d '\r') pending=$(docker compose exec -T redis redis-cli llen "$PREFIX"queues:crash | tr -d '\r')"
}

sql "delete from profiles where username='crash-test'" >/dev/null
PREFIX=$(docker compose exec -T app php artisan tinker --execute='echo config("database.redis.options.prefix");' | tr -d '\r\n')
docker compose exec -T app php artisan tinker --execute='
  $a = App\Models\Account::firstOrCreate(["name" => "crash"]);
  $p = App\Models\Profile::create(["account_id" => $a->id, "username" => "crash-test", "source" => "sim", "likes" => 120000, "revision" => 10, "revision_source" => "upstream"]);
  dispatch(new App\Jobs\RefreshProfile($p->id, $a->id, $p->username))->onQueue("crash");' >/dev/null
say "dispatched"; state

sql "begin; lock table refresh_attempts in exclusive mode; select pg_sleep(12); commit;" >/dev/null &
LOCK=$!
sleep 1
docker compose exec -T app sh -c 'php artisan queue:work redis --queue=crash --once >/dev/null 2>&1 & echo $! > /tmp/crash-worker.pid; wait' &
sleep 6
say "worker is stalled after its profile write:"; state
docker compose exec -T app sh -c 'kill -9 $(cat /tmp/crash-worker.pid)'
# The killed client's blocked INSERT must not complete on its own.
sql "select pg_terminate_backend(pid) from pg_stat_activity where wait_event_type='Lock' and query ilike 'insert into \"refresh_attempts\"%'" >/dev/null
say "worker killed with SIGKILL"
wait "$LOCK"; state

say "waiting for retry_after (90s) so Redis hands the job out again"
sleep 92
docker compose exec -T app php artisan queue:work redis --queue=crash --once >/dev/null
say "a new worker processed the redelivery"; state
