# Executes one bounded batch. Called by Task Scheduler, never by the web process.
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string]$PhpPath,
    [Parameter(Mandatory = $true)][string]$ProjectPath,
    [Parameter(Mandatory = $true)][string]$WorkerConfig,
    [Parameter(Mandatory = $true)][string]$LogDirectory
)
$ErrorActionPreference = 'Stop'
try {
    if (-not (Test-Path -LiteralPath $LogDirectory -PathType Container)) { throw 'Private log directory is missing.' }
    $log = Join-Path $LogDirectory 'mail-worker.log'
    # Retain one previous log, capped at 1 MiB per file. No recipient, code or credential output.
    if ((Test-Path -LiteralPath $log) -and (Get-Item -LiteralPath $log).Length -ge 1MB) {
        Move-Item -LiteralPath $log -Destination ($log + '.previous') -Force
    }
    Push-Location -LiteralPath $ProjectPath
    try {
        $output = & $PhpPath -d display_errors=0 -d log_errors=0 (Join-Path $ProjectPath 'bin\console.php') mail-worker "--worker=$WorkerConfig" --limit=20 2>$null
        $result = $LASTEXITCODE
    } finally { Pop-Location }
    # console.php emits bounded, sanitized JSON. Log only its known count fields.
    try {
        $json = ($output -join "`n") | ConvertFrom-Json
        $summary = @{ time = [DateTime]::UtcNow.ToString('o'); exit = $result }
        foreach ($key in @('accepted', 'expired', 'retry', 'failed')) {
            if ($null -ne $json.$key) { $summary[$key] = [int]$json.$key }
        }
        if ($result -ne 0) { $summary['status'] = 'Check private worker setup or failed queue items.' }
        $line = $summary | ConvertTo-Json -Compress
    } catch {
        $line = @{ time = [DateTime]::UtcNow.ToString('o'); exit = $result; status = 'Worker did not return a valid summary.' } | ConvertTo-Json -Compress
    }
    Add-Content -LiteralPath $log -Value $line -Encoding UTF8
    exit $result
} catch {
    # Do not echo PowerShell exception details, command arguments or configuration contents.
    Write-Error 'Mail worker could not run. Check private paths, PHP requirements and service-account permissions.'
    exit 1
}
