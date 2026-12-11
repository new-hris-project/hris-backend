# full-api: builds the empty databases from the structure scripts in this folder, in order (10-*.sql ... 70-*.sql; the number only sets the order).
# Each NN-<name>.sql becomes the database <name><Suffix> (utf8mb4 / utf8mb4_general_ci). hris_api itself is built by
# Laravel: create it with -HrisDatabase, then run "php artisan hris:migrate" with the .env of that server.
#
#   .\build-structure.ps1 -Client <mariadb.exe> -Cnf <defaults-extra-file> -Port 3308 [-Suffix _api] [-HrisDatabase hris_api] [-Recreate]
#
# Without -Recreate a database that already exists stops the run (nothing is dropped). With -Recreate every target
# database is dropped first: never use it against the old databases or production data.
param(
  [Parameter(Mandatory = $true)][string]$Client,
  [Parameter(Mandatory = $true)][string]$Cnf,
  [Parameter(Mandatory = $true)][int]$Port,
  [string]$DbHost = '127.0.0.1',
  [string]$Suffix = '_api',
  [string]$HrisDatabase = '',
  [switch]$Recreate
)
$ErrorActionPreference = 'Stop'
$dir = $PSScriptRoot
$old = @('hris', 'hris_full', 'ess_master', 'ess_transaction', 'hr_access', 'talent_recruitment', 'talent_development', 'psikotes', 'hr_master_2026', 'hr_transaksi_2026', 'payroll_2026')

function Invoke-Sql([string]$sql, [string]$db = '') {
  $ErrorActionPreference = 'Continue'  # mariadb writes errors on stderr; the exit code decides
  $a = @("--defaults-extra-file=$Cnf", "-h$DbHost", "-P$Port", '-N', '-B')
  if ($db) { $a += "-D$db" }
  $r = $sql | & $Client @a 2>&1
  if ($LASTEXITCODE -ne 0) { throw "SQL failed ($db): $r" }
  return $r
}

function New-Database([string]$name) {
  if ($name -notmatch '^[A-Za-z0-9_]+$' -or $old -contains $name) { throw "Database name not allowed: $name" }
  $exists = Invoke-Sql "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$name'"
  if ([int]"$exists" -gt 0) {
    if (-not $Recreate) { throw "$name already exists. Use -Recreate to drop and build it again." }
    Invoke-Sql "DROP DATABASE ``$name``" | Out-Null
  }
  Invoke-Sql "CREATE DATABASE ``$name`` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci" | Out-Null
}

$start = Get-Date
if ($HrisDatabase) { New-Database $HrisDatabase; "$HrisDatabase created (empty): run php artisan hris:migrate" }
foreach ($f in Get-ChildItem -Path $dir -Filter '*.sql' | Where-Object { $_.Name -match '^\d\d-' } | Sort-Object Name) {
  $name = ($f.BaseName -replace '^\d\d-', '') + $Suffix
  New-Database $name
  $a = @("--defaults-extra-file=$Cnf", "-h$DbHost", "-P$Port", "-D$name")
  $ErrorActionPreference = 'Continue'
  $r = Get-Content -Raw -Encoding UTF8 $f.FullName | & $Client @a 2>&1
  $ErrorActionPreference = 'Stop'
  if ($LASTEXITCODE -ne 0) { throw "$($f.Name) failed: $r" }
  $t = Invoke-Sql "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$name'"
  $k = Invoke-Sql "SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA='$name'"
  $p = Invoke-Sql "SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA='$name'"
  "{0,-26} tables={1} foreign_keys={2} routines={3}" -f $name, $t, $k, $p
}
"Done in {0:n0} s" -f ((Get-Date) - $start).TotalSeconds
