# Firebase Realtime Database for live updates

Super Admin picks **Reverb** or **Firebase** in Settings > Live updates. Firebase carries notifications and chat on every
server (local and live) whose database has Firebase selected. Each server's database needs the values saved once.

No service-account key is used (some organisations block key creation). The server writes with the **database secret**.

## 1. Firebase console

1. Create a project, add a **Web app** (gives apiKey, projectId, appId, authDomain).
2. Build > **Realtime Database** > Create database. Copy the database URL.
3. Project settings > **Service accounts** > **Database secrets** > Show. Copy the secret into Settings (stored encrypted, never shown again).
4. Realtime Database > Rules, publish:

```json
{
  "rules": {
    "rt": {
      "n": { "$k": { ".read": true } },
      "c": { "$k": { ".read": true } },
      "g": { "$k": { ".read": true } }
    }
  }
}
```

Nobody can write from a browser, and nobody can list `rt/n`, `rt/c` or `rt/g` (there is no read rule on those parents).
A browser can read only a path whose full key it already knows. Laravel writes with the database secret, which bypasses the rules.

## 2. How it works

- Every path ends in an unguessable key: `rt/n/{key}` notifications, `rt/c/{key}` chat-list changes, `rt/g/{key}` one group's messages.
  The key is an HMAC of the id with the server's `APP_KEY`. `GET /api/web/realtime/config` gives a person only their own keys and those of
  the groups they may read.
- Laravel writes each event and deletes it right after the response, so no data piles up and nothing readable remains stored.
- When the chat list changes, the browser fetches its keys again, so new groups are picked up.
- A screen that was offline catches up through the normal API refresh, the same as with Reverb.
- **Keep `APP_KEY` the same on every server that should share one Firebase project, and never change it while Firebase is in use** (changing it changes every key).
- Browsers do not sign in to Firebase, so the protection is the secrecy of the keys, not per-user rules.

## 3. Switching back

Choose Reverb in Settings. Reverb keys saved there override `.env`; blank means `.env` is used. Restart `reverb:start` after changing them.
