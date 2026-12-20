<#
  One-time local setup on Windows (PowerShell 5.1+). Safe to re-run.

    powershell -ExecutionPolicy Bypass -File scripts\setup.ps1

  1. PHP: creates php.ini if missing and enables the extensions the backend,
     Composer and PHPUnit need (openssl, curl, mbstring, fileinfo, zip, pdo_sqlite, sqlite3).
  2. Composer: uses `composer` from PATH, else downloads tools\composer.phar (checksum verified).
  3. backend-php: .env from .env.example + composer install.
  4. ml-service: Python virtual environment + requirements.
  5. frontend: npm ci.
  6. Runs every test suite once (PHP lint, PHPStan, PHPUnit, pytest, Angular tests).
#>
$ErrorActionPreference = 'Stop'
$Root = Split-Path -Parent $PSScriptRoot
Set-Location $Root

function Step($msg) { Write-Host "`n==> $msg" -ForegroundColor Cyan }
function Need($cmd, $hint) {
    if (-not (Get-Command $cmd -ErrorAction SilentlyContinue)) { throw "$cmd not found. $hint" }
}
function Run($exe, [string[]]$argv) {
    & $exe @argv
    if ($LASTEXITCODE -ne 0) { throw "Command failed ($LASTEXITCODE): $exe $($argv -join ' ')" }
}

Need php    'Install PHP 8.2+: winget install -e --id PHP.PHP.8.4  (then reopen PowerShell)'
Need python 'Install Python 3.11-3.13 from python.org or: winget install -e --id Python.Python.3.13'
Need node   'Install Node.js 24 LTS: winget install -e --id OpenJS.NodeJS.LTS'
Need npm    'npm comes with Node.js'

# ------------------------------------------------------------------ PHP extensions
Step 'Configuring PHP extensions'
$phpExe = (Get-Command php).Source
$item = Get-Item $phpExe
if ($item.LinkType -and $item.Target) { $phpExe = @($item.Target)[0] }     # winget installs a symlink
$phpDir = Split-Path -Parent $phpExe
$ini = (& php -r 'echo (string) php_ini_loaded_file();')
if (-not $ini) {
    $ini = Join-Path $phpDir 'php.ini'
    if (-not (Test-Path $ini)) {
        $template = Join-Path $phpDir 'php.ini-development'
        if (-not (Test-Path $template)) { throw "No php.ini and no php.ini-development in $phpDir" }
        Copy-Item $template $ini
        Write-Host "Created $ini"
    }
    # winget starts php.exe through a symlink, so PHP may not look next to the real binary:
    # PHPRC tells it where php.ini lives (this session + future windows).
    $env:PHPRC = $phpDir
    [Environment]::SetEnvironmentVariable('PHPRC', $phpDir, 'User')
    Write-Host "Set PHPRC=$phpDir (user environment variable)"
}
$text = Get-Content $ini -Raw
$orig = $text
$extDir = (Join-Path $phpDir 'ext') -replace '\\', '/'
if ($text -notmatch '(?m)^\s*extension_dir\s*=') {
    $text = $text -replace '(?m)^;\s*extension_dir\s*=\s*"ext"\s*$', "extension_dir = `"$extDir`""
}
foreach ($ext in 'openssl', 'curl', 'mbstring', 'fileinfo', 'zip', 'pdo_sqlite', 'sqlite3') {
    if ($text -match "(?m)^\s*extension\s*=\s*`"?(php_)?$ext(\.dll)?`"?\s*$") { continue }
    if ($text -match "(?m)^;\s*extension\s*=\s*$ext\s*$") {
        $text = $text -replace "(?m)^;\s*extension\s*=\s*$ext\s*$", "extension=$ext"
    } else {
        $text += "`r`nextension=$ext"
    }
}
if ($text -ne $orig) {
    Copy-Item $ini "$ini.bak" -Force
    Set-Content -Path $ini -Value $text -Encoding ASCII
    Write-Host "Updated $ini (backup: $ini.bak)"
}
$mods = (& php -m) -join ' '
foreach ($ext in 'openssl', 'mbstring', 'pdo_sqlite', 'json') {
    if ($mods -notmatch "(?i)\b$ext\b") { throw "PHP extension $ext is still not loaded - check $ini" }
}
& php -v | Select-Object -First 1

# ------------------------------------------------------------------ Composer
Step 'Composer'
$composer = Get-Command composer -ErrorAction SilentlyContinue
if ($composer) {
    $ComposerCmd = @('composer')
} else {
    $phar = Join-Path $Root 'tools\composer.phar'
    if (-not (Test-Path $phar)) {
        New-Item -ItemType Directory -Force (Split-Path $phar) | Out-Null
        Write-Host 'Downloading composer.phar from getcomposer.org'
        Run php @('-r', "copy('https://getcomposer.org/download/latest-stable/composer.phar', '$($phar -replace '\\','/')');")
        $expected = (& php -r "echo trim(file_get_contents('https://getcomposer.org/download/latest-stable/composer.phar.sha256'));").Split(' ')[0]
        $actual = (Get-FileHash $phar -Algorithm SHA256).Hash.ToLower()
        if ($expected -ne $actual) { Remove-Item $phar; throw 'composer.phar checksum mismatch' }
    }
    $ComposerCmd = @('php', $phar)
}
function Composer([string[]]$argv) {
    $rest = @()
    if ($ComposerCmd.Count -gt 1) { $rest = $ComposerCmd[1..($ComposerCmd.Count - 1)] }
    Run $ComposerCmd[0] ($rest + $argv)
}
Composer @('--version')

# ------------------------------------------------------------------ backend-php
Step 'backend-php: composer install'
Push-Location backend-php
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
Composer @('install', '--no-interaction')
Pop-Location

# ------------------------------------------------------------------ ml-service
Step 'ml-service: Python virtual environment'
Push-Location ml-service
if (-not (Test-Path .venv)) { Run python @('-m', 'venv', '.venv') }
$py = Join-Path (Get-Location) '.venv\Scripts\python.exe'
Run $py @('-m', 'pip', 'install', '--upgrade', 'pip', '--quiet')
Run $py @('-m', 'pip', 'install', '-r', 'requirements-dev.txt', '--quiet')
Pop-Location

# ------------------------------------------------------------------ frontend
Step 'frontend: npm ci'
Push-Location frontend
Run npm @('ci', '--no-audit', '--no-fund')
Pop-Location

# ------------------------------------------------------------------ tests
Step 'Tests: PHP lint + PHPStan + PHPUnit'
Push-Location backend-php
Run php @('bin/lint.php')
Run php @('vendor/bin/phpstan', 'analyse', '--memory-limit=1G', '--no-progress')
Run php @('vendor/bin/phpunit', '--testsuite', 'unit,feature')
Pop-Location

Step 'Tests: ml-service (pytest, incl. ML quality gate)'
Push-Location ml-service
Run $py @('-m', 'pytest', '-q', 'tests')
Pop-Location

Step 'Tests: Angular unit tests'
Push-Location frontend
Run npx @('ng', 'test', '--watch=false')
Pop-Location

Write-Host "`nSetup complete. Start everything with:  powershell -ExecutionPolicy Bypass -File scripts\run-dev.ps1" -ForegroundColor Green
