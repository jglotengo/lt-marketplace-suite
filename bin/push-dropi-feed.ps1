# ============================================================
# push-dropi-feed.ps1 — Empuja el feed diario de DropAnalytics
# al endpoint de ingesta de Lo Tengo (LTMS).
#
# Uso:
#   .\push-dropi-feed.ps1 -Url "https://lo-tengo.com.co" -Token "TU_TOKEN" `
#                          -Feed "C:\Users\User\IKI\dropi-analytics\dashboard\data.js"
#
# El token se configura en wp-admin → LT Marketplace → Configuración →
# "Dropi → KACHÉ" → "Token de ingesta del feed".
# ============================================================
param(
    [Parameter(Mandatory = $true)][string]$Url,
    [Parameter(Mandatory = $true)][string]$Token,
    [string]$Feed = "$PSScriptRoot\..\..\..\..\IKI\dropi-analytics\dashboard\data.js"
)

$ErrorActionPreference = 'Stop'

if (-not (Test-Path -LiteralPath $Feed)) {
    Write-Error "No existe el feed: $Feed"
    exit 1
}

$body = [System.Text.Encoding]::UTF8.GetBytes((Get-Content -LiteralPath $Feed -Raw -Encoding UTF8))
$endpoint = ($Url.TrimEnd('/')) + '/wp-json/ltms/v1/dropi/feed'

Write-Host "Enviando feed ($([math]::Round($body.Length / 1KB, 1)) KB) a $endpoint ..."

try {
    $resp = Invoke-RestMethod -Method Post -Uri $endpoint `
        -Headers @{ 'X-LTMS-Feed-Token' = $Token } `
        -ContentType 'application/json; charset=utf-8' `
        -Body $body -TimeoutSec 120
} catch {
    Write-Error "Fallo el envio: $($_.Exception.Message)"
    if ($_.Exception.Response) {
        $sr = New-Object System.IO.StreamReader($_.Exception.Response.GetResponseStream())
        Write-Error $sr.ReadToEnd()
    }
    exit 1
}

if ($resp.ok) {
    Write-Host "OK — feed almacenado en el servidor:"
    Write-Host "   productos : $($resp.productos)"
    Write-Host "   proveedores: $($resp.proveedores)"
    Write-Host "   fecha feed : $($resp.fecha_feed)"
    Write-Host "   archivo    : $($resp.path)"
    if ($resp.feed_url_auto) { Write-Host "   ltms_dropi_feed_url autoconfigurada en el servidor." }
} else {
    Write-Error "El servidor rechazo el feed: $($resp.error)"
    exit 1
}
