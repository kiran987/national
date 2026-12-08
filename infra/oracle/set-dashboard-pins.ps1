# Run from your own terminal. Copies the helper to the server and starts it; you type the numbers and PINs there.
$ssh = @('-i', "$env:USERPROFILE\.ssh\oracle-naa.key", '-o', 'IdentitiesOnly=yes')
scp @ssh "$PSScriptRoot\set-dashboard-pins.sh" ubuntu@192.18.149.38:/tmp/set-dashboard-pins.sh
if ($LASTEXITCODE -ne 0) { Write-Host 'Could not copy the helper to the server.'; exit 1 }
# tr removes Windows line endings; the helper is deleted afterwards.
ssh @ssh -t ubuntu@192.18.149.38 "tr -d '\015' < /tmp/set-dashboard-pins.sh > /tmp/set-dashboard-pins.run && sudo bash /tmp/set-dashboard-pins.run; rm -f /tmp/set-dashboard-pins.sh /tmp/set-dashboard-pins.run"
