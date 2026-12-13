[CmdletBinding()]
param(
    [Parameter(Mandatory)][string]$PhpPath,
    [ValidateRange(1024,65535)][int]$Port = 8777,
    [switch]$PublicOnly
)
$ErrorActionPreference = 'Stop'
$php = (Get-Item -LiteralPath $PhpPath).FullName
$project = Split-Path -Parent $PSScriptRoot
$runtime = Join-Path ([IO.Path]::GetTempPath()) ('academy-qr-demo-' + [guid]::NewGuid().ToString('n'))
$extensions = Join-Path (Split-Path -Parent $php) 'ext'
$options = @('-d', "extension_dir=$extensions")
foreach ($extension in @('pdo_sqlite','zip')) {
    & $php -r "exit(extension_loaded('$extension') ? 0 : 1);"
    if ($LASTEXITCODE -ne 0) { $options += @('-d', "extension=$extension") }
}
$boot = & $php @options (Join-Path $PSScriptRoot 'init-demo.php') $runtime
if ($LASTEXITCODE -ne 0) { throw 'Local demo setup failed.' }
$info = $boot | Out-String | ConvertFrom-Json
$previousConfig = $env:ACADEMY_CONFIG
$previousPublicOnly = $env:ACADEMY_PUBLIC_ONLY
$env:ACADEMY_CONFIG = $info.config
$env:ACADEMY_PUBLIC_ONLY = if ($PublicOnly) { '1' } else { '0' }
try {
    Write-Host "Card:   http://127.0.0.1:$Port/idcheck/226212827"
    if (-not $PublicOnly) {
        Write-Host "Admin:  http://127.0.0.1:$Port/idcheckadm/"
        Write-Host "Login:  $($info.username)"
        Write-Host "Password: $($info.password)"
        Write-Host "Local photos: $(Join-Path $runtime 'photos')"
    }
    Push-Location -LiteralPath $project
    try {
        & $php @options -S "127.0.0.1:$Port" 'tools/router.php'
    } finally {
        Pop-Location
    }
} finally {
    $env:ACADEMY_CONFIG = $previousConfig
    $env:ACADEMY_PUBLIC_ONLY = $previousPublicOnly
}
