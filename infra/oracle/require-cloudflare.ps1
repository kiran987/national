# Run from your own terminal. Copies the helper to the server and runs it there.
$ssh = @('-i', "$env:USERPROFILE\.ssh\oracle-naa.key", '-o', 'IdentitiesOnly=yes')
scp @ssh "$PSScriptRoot\require-cloudflare.sh" ubuntu@192.18.149.38:/tmp/require-cloudflare.sh
if ($LASTEXITCODE -ne 0) { Write-Host 'Could not copy the helper to the server.'; exit 1 }
# tr removes Windows line endings; the helper is deleted afterwards.
ssh @ssh -t ubuntu@192.18.149.38 "tr -d '\015' < /tmp/require-cloudflare.sh > /tmp/require-cloudflare.run && sudo bash /tmp/require-cloudflare.run; rm -f /tmp/require-cloudflare.sh /tmp/require-cloudflare.run"
