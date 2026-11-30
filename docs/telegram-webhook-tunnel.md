# Dedicated production Telegram webhook

The production tunnel publishes only `https://telegram-webhook.lhiestore.web.id/api/webhook/telegram`.
All other paths return 404 at the tunnel. The connector sends the existing storefront Host header to Nginx on `127.0.0.1:80`. Laravel still checks the same Telegram webhook secret. Do not change `APP_URL`, storefront DNS, payment callbacks, trusted proxy settings, or the original webhook route as part of this cutover.

The connector runs on the VPS as the `lhiestore-telegram-tunnel.service` systemd user unit. Its token is in a private file outside the repo, not in command arguments or the unit. The unit is enabled, and systemd lingering is enabled for the service account. Check it with `systemctl --user is-active lhiestore-telegram-tunnel.service`. This tunnel still shares the production VPS; it is not failover for a VPS outage.

## Roll out and verify

1. Deploy the version that supports the host marker **before** creating it or changing Telegram. With the marker absent, both `telegram:webhook:set` and `ops:check-telegram-webhook` still use the storefront URL. Do not overlap a webhook cutover with a release.
2. Verify the new URL returns 403 for an unauthenticated JSON POST, rejects other paths with 404, and the original storefront still passes `/up`.
3. On the VPS, as the deployment operator, configure the dedicated hostname and register it:

   ```sh
   docker exec -u laravel telegram-bot-prod-app-1 sh -ec '
     umask 077
     marker=storage/app/telegram-webhook-host
     tmp=$(mktemp "$marker.XXXXXX")
     trap "rm -f \"$tmp\"" EXIT
     printf "%s\n" telegram-webhook.lhiestore.web.id > "$tmp"
     mv "$tmp" "$marker"
     php artisan telegram:webhook:set
   '
   ```

   The marker lives in shared persistent application storage. It contains no secret. The command reuses the configured secret and supported update types and explicitly preserves pending updates. If Telegram does not confirm the change, check the actual registration before deciding whether to retry or roll back.
4. Run `docker exec telegram-bot-prod-app-1 php artisan ops:check-telegram-webhook --max-pending=0 --observation-seconds=30 --sample-interval=5`. Telegram may report an error from the old route for up to five minutes; compare its timestamp to cutover and investigate any new errors. Confirm `/start` and opening the catalog in a real Telegram chat, and check `/up` on the storefront again. The tunnel does not change the bot's outbound connection to `api.telegram.org`.

## Roll back

Remove the marker and re-register the storefront URL without dropping updates:

```sh
docker exec -u laravel telegram-bot-prod-app-1 sh -ec '
  rm -f storage/app/telegram-webhook-host
  php artisan telegram:webhook:set
'
```

Verify registration before stopping the connector. Do this rollback before deploying an older version that does not support the marker.
