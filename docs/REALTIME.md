# Realtime chat and notifications (Laravel Reverb)

Replaces the Supabase realtime of the live site. REST stays as the fallback, so polling keeps working.

## Channels (the browser logs in with the same Bearer token, POST /api/v1/broadcasting/auth)

| Channel | Events | Same as Supabase |
|---|---|---|
| private `user.{id}` | `message.created`, `message.updated`, `message.deleted`, `interest.created`, `interest.updated` | "global-notifications" (header bell) |
| private `conversation.{id}` | `message.created`, `message.updated`, `message.deleted`, `read.updated`, `block.changed` | "conversation:{id}" |
| presence `online` (join `presence-online`) | here, joining, leaving | "online-users" |

Only the two members of a chat can listen to `conversation.{id}`. Nobody can listen to another member's `user.{id}`.
The events come from the database tables (`messages`, `interests`, `message_read_states`, `user_blocks`) through
`App\Support\RealtimeBridge`, so the existing controllers did not change. A broadcast error is logged and never fails the API call.

## One time setup (local)

    composer require laravel/reverb
    php artisan reverb:install          (say no if it asks to install node packages)

1. `bootstrap/providers.php`: add `App\Providers\RealtimeServiceProvider::class,` to the array.
2. `.env`: `BROADCAST_CONNECTION=reverb` (reverb:install adds the REVERB_* values).
3. `phpunit.xml`: add `<env name="BROADCAST_CONNECTION" value="null"/>` so tests never try to reach Reverb.
4. Start the socket server in its own terminal and keep it open: `php artisan reverb:start --debug`
5. `php artisan route:clear` then `php artisan test`

Check by hand (this proves the real controllers fire the events): keep `reverb:start --debug` open, send a message with
Postman, and you must see a `message.created` line for `conversation.<id>` in the Reverb window. If nothing shows,
tell me which model or call saves messages.

## Production

- Reverb is a process that must stay running (Supervisor or systemd). Shared hosting cannot do this, use a VPS or cloud.
- Put it behind HTTPS (wss), for example an nginx proxy from your domain to port 8080.
- After each deploy: `php artisan reverb:restart`.
- Set `allowed_origins` in `config/reverb.php` to the website address.
- If Reverb is down the API still works, the browser just falls back to the REST calls.

## Frontend

    npm i laravel-echo pusher-js

`.env` of the website: `VITE_API_URL`, `VITE_REVERB_APP_KEY`, `VITE_REVERB_HOST`, `VITE_REVERB_PORT`, `VITE_REVERB_SCHEME` (same values as REVERB_* on the server).
Copy `realtime.ts` into `src/lib/`. It has `subscribeConversation` (same arguments as today), `subscribeNotifications` and `trackPresence`.
