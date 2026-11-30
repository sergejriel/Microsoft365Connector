$ErrorActionPreference = 'Stop'

$php = Get-Command php.exe -CommandType Application | Select-Object -First 1
$modules = & $php.Source -m
if ($LASTEXITCODE -ne 0 -or $modules -notcontains 'openssl') {
    throw "PHP at '$($php.Source)' could not load OpenSSL. Check the WAMP PHP CLI configuration."
}

if (-not $env:OPENSSL_CONF) {
    $env:OPENSSL_CONF = Join-Path (Split-Path -Parent $php.Source) 'extras\ssl\openssl.cnf'
}
if (-not (Test-Path -LiteralPath $env:OPENSSL_CONF -PathType Leaf)) {
    throw "OpenSSL configuration not found at '$env:OPENSSL_CONF'. Set OPENSSL_CONF to a valid openssl.cnf file."
}

$defaultCallback = 'http://localhost/exface/api/oauth2client'
do {
    $callback = (Read-Host "PowerUI callback URL [$defaultCallback]").Trim()
    if (-not $callback) {
        $callback = $defaultCallback
    }
    if ($callback -cmatch '\Ahttps?://(?:localhost|127\.0\.0\.1)(?::[0-9]{1,5})?(?:/[A-Za-z0-9._~-]+)*/api/oauth2client\z') {
        break
    }
    Write-Host 'Enter a localhost or 127.0.0.1 URL ending in /api/oauth2client.'
} while ($true)

if (-not $env:LOCALAPPDATA) {
    throw 'LOCALAPPDATA is not set. Start the mock from your Windows user account.'
}
$secretDirectory = Join-Path $env:LOCALAPPDATA 'AzureGraphMock'
$secretPath = Join-Path $secretDirectory 'client-secret.txt'
if (-not (Test-Path -LiteralPath $secretPath)) {
    New-Item -ItemType Directory -Path $secretDirectory -Force | Out-Null
    New-Item -ItemType File -Path $secretPath -Value ('mock-' + [guid]::NewGuid().ToString('N')) | Out-Null
}
$secret = ([System.IO.File]::ReadAllText($secretPath)).Trim()
if ($secret -cnotmatch '\Amock-[0-9a-f]{32}\z') {
    throw "Invalid local test secret in '$secretPath'. To reset it, delete the file, restart the mock and update client_secret in PowerUI."
}

$mockRoot = Join-Path ([System.IO.Path]::GetTempPath()) ('exface-azure-mock-' + [guid]::NewGuid().ToString('N'))
$public = Join-Path $mockRoot 'public'
$env:AZURE_GRAPH_MOCK_DIR = Join-Path $mockRoot 'runtime'
New-Item -ItemType Directory -Path $public, $env:AZURE_GRAPH_MOCK_DIR | Out-Null
Copy-Item -LiteralPath (Join-Path $PSScriptRoot 'fixture.json') -Destination $env:AZURE_GRAPH_MOCK_DIR

$env:AZURE_GRAPH_MOCK_CALLBACK = $callback
$env:AZURE_GRAPH_MOCK_SECRET = $secret
# A single worker keeps one-time code redemption sequential.
$env:PHP_CLI_SERVER_WORKERS = $null

Write-Host "Mock URL: http://127.0.0.1:8765/"
Write-Host "PowerUI callback: $callback"
Write-Host "Fixture and logs: $env:AZURE_GRAPH_MOCK_DIR"
Write-Host "Local test secret: $env:AZURE_GRAPH_MOCK_SECRET"
Write-Host 'Keep this window open while testing. Press Ctrl+C to stop.'
& $php.Source -S '127.0.0.1:8765' -t $public (Join-Path $PSScriptRoot 'router.php')
exit $LASTEXITCODE
