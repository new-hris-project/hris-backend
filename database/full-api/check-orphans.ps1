# full-api, after move-data: lists NIK values in the _api databases that are not in hris_api.employees (orphans).
# Uses fk-dropped.tsv: every dropped foreign key that pointed to mst_biodata(nik). Nothing is deleted; the counts are
# written to check-orphans-report.tsv for the owners to decide.
#
#   .\check-orphans.ps1 -Client <mariadb.exe> -Cnf <defaults-extra-file> -Port 3308 [-Suffix _api]
param(
  [Parameter(Mandatory = $true)][string]$Client,
  [Parameter(Mandatory = $true)][string]$Cnf,
  [Parameter(Mandatory = $true)][int]$Port,
  [string]$DbHost = '127.0.0.1',
  [string]$Suffix = '_api',
  [string]$Report = (Join-Path $PSScriptRoot 'check-orphans-report.tsv')
)
$ErrorActionPreference = 'Stop'
$out = @("database`ttable`tcolumn`tdistinct_nik_not_in_employees`trows")
$total = 0
$seen = @{}
foreach ($line in Get-Content (Join-Path $PSScriptRoot 'fk-dropped.tsv') | Select-Object -Skip 1) {
  $p = $line -split "`t"
  if ($p[4] -notmatch '\.mst_biodata$' -or $p[3] -match ',') { continue }
  $db = $p[0] + $Suffix; $t = $p[1]; $c = $p[3]
  if ($seen.ContainsKey("$db.$t.$c")) { continue }
  $seen["$db.$t.$c"] = $true
  $sql = "SELECT COUNT(DISTINCT x.``$c``), COUNT(*) FROM ``$db``.``$t`` x WHERE x.``$c`` IS NOT NULL AND x.``$c`` <> '' " +
    "AND NOT EXISTS (SELECT 1 FROM ``hris$Suffix``.employees e WHERE e.employee_no = CONVERT(x.``$c`` USING utf8mb4) COLLATE utf8mb4_unicode_ci)"
  $ErrorActionPreference = 'Continue'
  # the client now and then gives an empty answer on Windows: ask again, and stop when it stays empty
  for ($i = 0; $i -lt 3; $i++) {
    $raw = @($sql | & $Client "--defaults-extra-file=$Cnf" "-h$DbHost" "-P$Port" -N -B 2>&1 | ForEach-Object { "$_" })
    $r = @($raw | Where-Object { $_ -match "^\d+`t\d+$" })
    if ($r.Count) { break }
  }
  if (-not $r.Count) { throw "No answer for $db.$t.$c`: $($raw -join ' ')" }
  $v = $r[0] -split "`t"
  if ([int]$v[0] -gt 0) { $out += "$db`t$t`t$c`t$($v[0])`t$($v[1])"; $total += [int]$v[1] }
}
$out | Set-Content -Encoding utf8 $Report
"Columns with orphan NIK: $($out.Count - 1), rows: $total. Report: $Report"
