param([string]$XamppPath = 'C:\xampp')

$databasePath = Join-Path (Split-Path -Parent $PSScriptRoot) '.local-db'
$serverPath = Join-Path $XamppPath 'mysql\bin\mysqld.exe'
if (-not (Test-Path -LiteralPath $databasePath -PathType Container)) {
    throw 'The workspace database folder is missing. See README.md for a fresh XAMPP setup.'
}
if (-not (Test-Path -LiteralPath $serverPath -PathType Leaf)) {
    throw 'XAMPP MariaDB was not found. Pass its installation path with -XamppPath.'
}
$client = [Net.Sockets.TcpClient]::new()
try {
    $client.Connect('127.0.0.1', 33306)
    Write-Output 'Port 33306 is already listening.'
    return
} catch [Net.Sockets.SocketException] {
    # Start the workspace instance below.
} finally {
    $client.Dispose()
}
Start-Process -FilePath $serverPath -ArgumentList @(
    '--no-defaults'
    '--bind-address=127.0.0.1'
    '--port=33306'
    ('--datadir="' + $databasePath + '"')
) -WindowStyle Hidden
Write-Output 'Started workspace MariaDB on 127.0.0.1:33306.'
