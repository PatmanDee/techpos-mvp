# ZimOrbit POS app (Stage 2.5 spike)

Expo (SDK 58) Android app: register the phone once, unlock with a PIN, sell offline with a
split-currency payment, and sync through PowerSync and `POST /api/v1/sync/upload`
([ADR 0012](../../docs/adr/0012-sync-spike-server-side.md),
[ADR 0013](../../docs/adr/0013-sync-spike-device.md)).

It needs a **development build**: PowerSync, SQLCipher and native PBKDF2 do not run in Expo Go.

For setting up a PC, building on Windows and running on the Android emulator, follow
[SETUP.md](../../SETUP.md) at the repository root. This file covers the spike.

## Before you start

- PowerSync is running locally (`infra/powersync/README.md`). `POWERSYNC_URL` in
  `apps/platform/.env` is this PC's Wi-Fi address, e.g. `http://192.168.1.10:8080`.
- The phone and this PC are on the same Wi-Fi.
- You have a free Expo account (https://expo.dev/signup).

## 1. Make the API reachable from the phone

The Herd site `techpos-mvp.test` only resolves on this PC. For the spike, serve the API on
the network as well (Windows will ask to allow it on private networks; say yes):

```powershell
cd apps\platform
php artisan serve --host=0.0.0.0 --port=8000
```

The app's server address is then `http://<this PC's Wi-Fi IP>:8000`.

## 2. Give yourself a PIN

In the back office (<http://techpos-mvp.test>), open **Settings → Employees**, then **Set PIN**
on your own row. Staff PINs are set on the same page (ADR 0014).

## 3. Build and install the app (once, and after native changes)

From `apps/pos-mobile`:

```powershell
pnpm dlx eas-cli@latest login
pnpm dlx eas-cli@latest build --profile development --platform android
```

The first build asks to create the EAS project (it adds a project id to `app.json`) and to
generate an Android keystore: accept both. When it finishes, open the link on the phone and
install the APK.

## 4. Run it

```powershell
cd apps\pos-mobile
pnpm start
```

Open the installed ZimOrbit app on the phone. It finds the dev server on the same Wi-Fi (or
scan the QR code shown in the terminal).

## The spike, step by step

1. **Register:** enter the server address, your phone and password, choose the shop, and
   enter your authenticator code.
2. **Unlock** with your PIN once the staff list has downloaded.
3. **Go offline** (airplane mode). Sell one item and pay in two currencies, e.g. USD 10 plus
   R40 for USD 12.00, or USD 10 for USD 9.50 with the change in ZWG.
4. **Go online.** The header shows the queue emptying. The sale appears on the second phone,
   registered the same way.
5. **Sales tab → Spike measurements:** PIN check time, sale write time, upload time and
   payload size. For memory, run `adb shell dumpsys meminfo zw.co.zimorbit.pos` with the phone
   on USB, or read the Android developer options' memory page.

## Checks

```powershell
pnpm test            # upload mapping and amount parsing
pnpm types:check
pnpm check
```
