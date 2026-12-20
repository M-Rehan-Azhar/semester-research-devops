<#
  Run every check (what CI runs), plus the PHP<->ml-service parity tests if ml-service is running.

    powershell -ExecutionPolicy Bypass -File scripts\test-all.ps1
#>
$ErrorActionPreference = 'Stop'
$Root = Split-Path -Parent $PSScriptRoot
function Run($exe, [string[]]$argv) { & $exe @argv; if ($LASTEXITCODE -ne 0) { throw "Failed: $exe $($argv -join ' ')" } }

Push-Location (Join-Path $Root 'backend-php')
Run php @('bin/lint.php')
Run php @('vendor/bin/phpstan', 'analyse', '--memory-limit=1G', '--no-progress')
Run php @('vendor/bin/phpunit')      # integration suite is skipped if ml-service is not running
Pop-Location

Push-Location (Join-Path $Root 'ml-service')
Run '.venv\Scripts\python.exe' @('-m', 'ruff', 'check', '.', '..\research\pipeline')
Run '.venv\Scripts\python.exe' @('-m', 'pytest', '-q', 'tests')
Pop-Location

Push-Location (Join-Path $Root 'frontend')
Run npx @('ng', 'test', '--watch=false')
Run npx @('ng', 'build', '--configuration', 'production')
Pop-Location
Write-Host 'All checks passed.' -ForegroundColor Green
