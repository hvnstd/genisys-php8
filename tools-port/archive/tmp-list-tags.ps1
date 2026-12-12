$r = Invoke-WebRequest -UseBasicParsing 'https://windows.php.net/downloads/releases/archives/' -TimeoutSec 40
$names = [regex]::Matches($r.Content, 'href="([^"]+\.zip)"') | ForEach-Object { $_.Groups[1].Value }
$names | Where-Object { $_ -match '^php-8\.5\.[0-3]-Win32' }
