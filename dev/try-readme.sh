#!/usr/bin/env bash
# Follows README.md in a new Laravel application, with nothing that the README does not say.
# dev/try-readme.sh <empty folder>, with DB_CONNECTION, DB_HOST, DB_DATABASE... in the environment. The database must be empty.
set -euo pipefail
package="$(cd "$(dirname "$0")/.." && pwd)"
app="$1"

# Runs a command only if the README has it, after the previous one, so that both change together.
line=0
follow() {
  local found
  found=$(grep -nxF -- "$1" "$package/README.md" | cut -d: -f1 | head -1)
  [ "${found:-0}" -gt "$line" ] || { echo "README.md does not say, or not in this order: $1" >&2; exit 1; }
  line=$found
  echo "> $1 ${2:-}"
  eval "$1 ${2:-}"
}

composer create-project --quiet --prefer-dist laravel/laravel "$app"
cd "$app"
# In its files, as a person would: a variable of the environment wins over phpunit.xml and would hide what it says.
sed -i '/^#\? \?DB_/d' .env
for name in $(compgen -e DB_); do
  echo "$name=${!name}" >> .env
  if [ "$name" = DB_CONNECTION ] || [ "$name" = DB_DATABASE ]; then
    grep -q "<env name=\"$name\"" phpunit.xml || { echo "phpunit.xml has no $name" >&2; exit 1; }
    sed -i "s#<env name=\"$name\" value=\"[^\"]*\"/>#<env name=\"$name\" value=\"${!name}\"/>#" phpunit.xml
  fi
  unset "$name"
done
# A copy, not a link: only what would be downloaded from the registry.
mkdir "$app/.package"
git -C "$package" -c safe.directory="$package" archive --worktree-attributes HEAD | tar -x -C "$app/.package"
cp "$package/README.md" "$app/.package/"
composer config repositories.sole-claim "{\"type\":\"path\",\"url\":\"$app/.package\",\"options\":{\"symlink\":false,\"versions\":{\"sole-claim/sole-claim\":\"0.1.0\"}}}"
follow "composer require sole-claim/sole-claim" "--quiet"
follow "php artisan vendor:publish --tag=sole-claim-migrations"

# Every PHP block of the README that starts with the name of its file.
awk '/^```php$/ {code = 1; next} /^```$/ {code = 0; file = ""} code && /^<\?php \/\/ / {file = $3; folder = file; sub(/[^/]*$/, "", folder); system("mkdir -p " folder); print "<?php" > file; next} code && file {print > file}' "$package/README.md"
follow "php artisan migrate" "--force"

# 25 to welcome, one with an address that no mailer accepts and one who leaves before the job starts.
php artisan tinker --execute '
    App\Models\User::factory()->count(25)->create();
    App\Models\User::factory()->create(["email" => "ana..lopez@example.com"]);
    App\Models\User::factory()->create(["email" => "gone@example.com"]);'
php artisan schedule:run
php artisan tinker --execute 'App\Models\User::where("email", "gone@example.com")->delete();'
follow "php artisan queue:work" "--stop-when-empty"
php artisan tinker --execute '
    $sent = substr_count(file_get_contents(storage_path("logs/laravel.log")), "Subject: Welcome");
    $closed = DB::table("work_units")->where("outcome", "sent")->count();
    $welcomed = App\Models\User::whereNotNull("welcomed_at")->count();
    $others = DB::table("work_units")->where("outcome", "<>", "sent")->orderBy("outcome")->pluck("outcome")->implode(", ");
    $failed = DB::table("failed_jobs")->count();
    echo "$sent emails, $closed units closed, $welcomed users welcomed, others: $others, $failed failed jobs\n";
    file_put_contents("result", "$sent $closed $welcomed $others $failed");'
[ "$(cat result)" = "25 25 25 deleted, invalid address 0" ]

php artisan test --filter=WelcomeUsersTest
