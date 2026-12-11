# full-api: copies the data of the old databases into the new _api databases (built empty by build-structure.ps1 and
# hris:migrate), on one server. The old databases are only read. Ids and AUTO_INCREMENT values stay the same.
# Every table is then checked: row count and a checksum of all columns, old against new (report: move-data-report.tsv).
#
#   .\move-data.ps1 -Client <mariadb.exe> -Cnf <defaults-extra-file> -Port 3308 [-SourcePrefix src_] [-Suffix _api] [-HrisSource hris_full]
#
# The sources are <SourcePrefix><old name>: on a test server the dumps of one backup restored side by side (one snapshot
# moment); in production use -SourcePrefix '' to read the old databases on the same server. A target table that already
# has rows stops the run: build the structure again first.
param(
  [Parameter(Mandatory = $true)][string]$Client,
  [Parameter(Mandatory = $true)][string]$Cnf,
  [Parameter(Mandatory = $true)][int]$Port,
  [string]$DbHost = '127.0.0.1',
  [string]$SourcePrefix = 'src_',
  [string]$Suffix = '_api',
  [string]$HrisSource = 'hris_full',
  [string]$Report = (Join-Path $PSScriptRoot 'move-data-report.tsv')
)
$ErrorActionPreference = 'Stop'

function Invoke-Sql([string]$sql) {
  $ErrorActionPreference = 'Continue'  # mariadb writes errors on stderr; the exit code decides
  $r = $sql | & $Client "--defaults-extra-file=$Cnf" "-h$DbHost" "-P$Port" -N -B 2>&1
  if ($LASTEXITCODE -ne 0) { throw "SQL failed: $r`n$sql" }
  return @($r | ForEach-Object { "$_" })
}

$S = $SourcePrefix
# target database => list of @(source database, only these tables or $null for every table the target has)
$plan = [ordered]@{
  "hris$Suffix"               = @(@("$S$HrisSource", $null), @("${S}hr_master_2026", @('mst_struktur_organisasi', 'mst_struktur_organisasi_detail')),
                                  @("${S}hr_transaksi_2026", @('trn_struktur_organisasi', 'trn_struktur_organisasi_coordinated', 'trn_so_change_request', 'trn_so_change_request_approval', 'trn_so_change_request_so_detail', 'trn_so_change_request_trn_people')))
  "ess_master$Suffix"         = @(,@("${S}ess_master", $null))
  "ess_transaction$Suffix"    = @(@("${S}ess_transaction", $null), @("${S}hr_master_2026", @('notification', 'notification_recipient', 'notification_target', 'approval_email_token')))
  "hr_access$Suffix"          = @(@("${S}hr_access", $null), @("${S}hr_master_2026", @('users', 'personal_access_token', 'personal_access_token_details')))
  "talent_recruitment$Suffix" = @(,@("${S}talent_recruitment", $null))
  "talent_development$Suffix" = @(,@("${S}talent_development", $null))
  "psikotes$Suffix"           = @(,@("${S}psikotes", $null))
}
$skip = @('migrations')   # hris_api keeps the migrations of its own build (other databases copy theirs)

function Get-Columns([string]$db, [string]$t) {
  Invoke-Sql "SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$db' AND TABLE_NAME='$t' AND EXTRA NOT LIKE '%GENERATED%' ORDER BY ORDINAL_POSITION" |
    ForEach-Object { $p = $_ -split "`t"; [pscustomobject]@{ Name = $p[0]; Type = $p[1] } }
}

function Get-Check([string]$db, [string]$t, $cols) {
  $parts = foreach ($c in $cols) {
    $q = "``$($c.Name)``"
    if ($c.Type -match 'blob|binary') { "IFNULL(HEX($q),'~')" } else { "IFNULL(CONVERT($q USING utf8mb4),'~')" }
  }
  $sql = "SELECT COUNT(*), COALESCE(SUM(CRC32(CONCAT_WS('|',$($parts -join ',')))),0) FROM ``$db``.``$t``"
  # the client now and then gives an empty answer on Windows: ask again, and stop when it stays empty
  for ($i = 0; $i -lt 3; $i++) {
    $r = @(Invoke-Sql $sql | Where-Object { $_ -match "^\d+`t\d+$" })
    if ($r.Count) { return $r[0] }
  }
  throw "No checksum for $db.$t"
}

$start = Get-Date
$lines = @("target`ttable`tsource`trows_old`trows_new`tchecksum`tseconds")
$bad = 0
foreach ($target in $plan.Keys) {
  $targetTables = @(Invoke-Sql "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='$target' AND TABLE_TYPE='BASE TABLE'")
  $done = @{}
  foreach ($src in $plan[$target]) {
    $srcDb = $src[0]; $only = $src[1]
    $srcTables = @(Invoke-Sql "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='$srcDb' AND TABLE_TYPE='BASE TABLE'")
    foreach ($t in $targetTables) {
      if (($target -eq "hris$Suffix" -and $skip -contains $t) -or $done.ContainsKey($t) -or $srcTables -notcontains $t) { continue }
      if ($null -ne $only -and $only -notcontains $t) { continue }
      $done[$t] = $true
      $s = Get-Date
      $tc = @(Get-Columns $target $t); $sc = @(Get-Columns $srcDb $t | ForEach-Object Name)
      $cols = @($tc | Where-Object { $sc -contains $_.Name })
      $missing = @($tc | Where-Object { $sc -notcontains $_.Name } | ForEach-Object Name)
      $has = @(Invoke-Sql "SELECT COUNT(*) FROM ``$target``.``$t``")
      $seeded = 0
      if ([int]$has[0] -gt 0) {
        # hris:migrate writes a few start rows (settings, access groups); the old HRIS database has the real ones
        if ($target -ne "hris$Suffix") { throw "$target.$t already has rows. Build the structure again first." }
        $seeded = [int]$has[0]
        Invoke-Sql "SET FOREIGN_KEY_CHECKS=0; DELETE FROM ``$target``.``$t``;" | Out-Null
      }
      $list = ($cols | ForEach-Object { "``$($_.Name)``" }) -join ','
      Invoke-Sql "SET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO'; SET FOREIGN_KEY_CHECKS=0; SET UNIQUE_CHECKS=0;
        INSERT INTO ``$target``.``$t`` ($list) SELECT $list FROM ``$srcDb``.``$t``;" | Out-Null
      $ai = @(Invoke-Sql "SELECT IFNULL(AUTO_INCREMENT,0) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$srcDb' AND TABLE_NAME='$t'")
      if ([long]$ai[0] -gt 1) { Invoke-Sql "ALTER TABLE ``$target``.``$t`` AUTO_INCREMENT=$($ai[0])" | Out-Null }
      $old = (Get-Check $srcDb $t $cols) -split "`t"; $new = (Get-Check $target $t $cols) -split "`t"
      $ok = ($old[0] -eq $new[0]) -and ($old[1] -eq $new[1])
      if (-not $ok) { $bad++ }
      $note = if ($ok) { 'same' } else { "DIFFERENT ($($old[1]) / $($new[1]))" }
      if ($missing.Count) { $note += " (not in old table: $($missing -join ','))" }
      if ($seeded) { $note += " (replaced $seeded start rows of hris:migrate)" }
      $lines += "$target`t$t`t$srcDb`t$($old[0])`t$($new[0])`t$note`t{0:n1}" -f ((Get-Date) - $s).TotalSeconds
    }
  }
  $left = @($targetTables | Where-Object { -not $done.ContainsKey($_) -and -not ($target -eq "hris$Suffix" -and $skip -contains $_) })
  if ($left.Count) { $lines += "$target`t$($left -join ',')`t(no source)`t`t`t`t" }
  "{0,-26} tables copied={1}" -f $target, $done.Count
}
$lines | Set-Content -Encoding utf8 $Report
"Different tables: $bad. Done in {0:n0} s. Report: $Report" -f ((Get-Date) - $start).TotalSeconds
if ($bad) { exit 1 }
