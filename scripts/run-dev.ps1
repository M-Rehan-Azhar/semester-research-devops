<#
  Start the three local services in their own windows, then open the app.

    powershell -ExecutionPolicy Bypass -File scripts\run-dev.ps1

    ml-service  (Python, trained CatBoost models)  http://127.0.0.1:5001/health
    backend-php (PHP REST API)                     http://127.0.0.1:8000/api/health
    frontend    (Angular dev server, proxies /api) http://localhost:4200
#>
$ErrorActionPreference = 'Stop'
$Root = Split-Path -Parent $PSScriptRoot

$py = Join-Path $Root 'ml-service\.venv\Scripts\python.exe'
if (-not (Test-Path $py)) { throw 'Run scripts\setup.ps1 first.' }
& $py -c "import flask, catboost, pandas" 2>$null
if ($LASTEXITCODE -ne 0) { throw 'ml-service packages are missing - run scripts\setup.ps1 and wait for "Setup complete".' }
if (-not (Test-Path (Join-Path $Root 'frontend\node_modules\.bin'))) { throw 'frontend\node_modules is missing - run scripts\setup.ps1 and wait for "Setup complete".' }
if (-not (Test-Path (Join-Path $Root 'backend-php\vendor\autoload.php'))) { throw 'backend-php\vendor is missing - run scripts\setup.ps1 first.' }

function Start-DevWindow($title, $dir, $command) {
    $cmd = "`$Host.UI.RawUI.WindowTitle = '$title'; Set-Location '$dir'; $command"
    Start-Process powershell -ArgumentList '-NoExit', '-ExecutionPolicy', 'Bypass', '-Command', $cmd | Out-Null
}

Start-DevWindow 'ml-service :5001' (Join-Path $Root 'ml-service') "& '$py' app.py"
Start-DevWindow 'backend-php :8000' (Join-Path $Root 'backend-php') 'php -S 127.0.0.1:8000 -t public public/index.php'
Start-DevWindow 'frontend :4200' (Join-Path $Root 'frontend') 'npx ng serve --proxy-config proxy.conf.json'

Write-Host 'Waiting for the services...'
$deadline = (Get-Date).AddSeconds(120)
while ((Get-Date) -lt $deadline) {
    try {
        $h = Invoke-RestMethod -Uri 'http://127.0.0.1:8000/api/health' -TimeoutSec 3
        if ($h.status -eq 'ok') {
            Invoke-WebRequest -Uri 'http://localhost:4200/' -UseBasicParsing -TimeoutSec 3 | Out-Null
            Write-Host "API: $($h.status) (model v$($h.model_version), ml-service $($h.ml_service.status))" -ForegroundColor Green
            Start-Process 'http://localhost:4200'
            exit 0
        }
    } catch { }
    Start-Sleep -Seconds 2
}
Write-Warning 'Services did not become healthy within 2 minutes - check the three windows for errors.'
