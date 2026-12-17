# Laragon tools (PHP, Composer, Node, MySQL, Git) ke ei terminal session er PATH e add kore.
# Use:  . .\dev-env.ps1      (shuru te dot + space dite hobe)
$laragon = 'C:\laragon\bin'
$paths = @(
    "$laragon\php\php-8.3.37-Win32-vs16-x64",
    "$laragon\composer",
    "$laragon\nodejs\node-v22",
    "$laragon\mysql\mysql-8.4.3-winx64\bin",
    "$laragon\git\cmd"
)
foreach ($p in $paths) {
    if ((Test-Path $p) -and ($env:Path -notlike "*$p*")) { $env:Path = "$p;$env:Path" }
}
Write-Host "PHP:      $(php -r 'echo PHP_VERSION;')"
Write-Host "Composer: $((composer --version 2>$null) -replace 'Composer version ','' -split ' ' | Select-Object -First 1)"
Write-Host "Node:     $(node -v)   npm: $(npm -v)"
Write-Host "MySQL:    $((mysql --version) -replace '^.*Ver\s+(\S+).*$','$1')"
