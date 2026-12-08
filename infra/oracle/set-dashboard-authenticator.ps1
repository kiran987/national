# Run from your own terminal. Copies the helper to the server and starts it; the key appears only on your screen.
$ssh = @('-i', "$env:USERPROFILE\.ssh\oracle-naa.key", '-o', 'IdentitiesOnly=yes')
scp @ssh "$PSScriptRoot\set-dashboard-authenticator.sh" ubuntu@192.18.149.38:/tmp/set-dashboard-authenticator.sh
if ($LASTEXITCODE -ne 0) { Write-Host 'Could not copy the helper to the server.'; exit 1 }
# tr removes Windows line endings; the helper is deleted afterwards.
ssh @ssh -t ubuntu@192.18.149.38 "tr -d '\015' < /tmp/set-dashboard-authenticator.sh > /tmp/set-dashboard-authenticator.run && sudo bash /tmp/set-dashboard-authenticator.run; rm -f /tmp/set-dashboard-authenticator.sh /tmp/set-dashboard-authenticator.run"
