# Setting up ZimOrbit on a Windows PC

This guide sets up the server (Laravel API and back office), PowerSync and the Android till app
(`apps/pos-mobile`) on one Windows PC, then shows how to start them each day. Run commands in
PowerShell from the repository root unless a step says otherwise.

More detail lives in:

- [infra/powersync/README.md](infra/powersync/README.md): PowerSync's one-time setup and what to
  do after a stream or table changes;
- [apps/pos-mobile/README.md](apps/pos-mobile/README.md): what the till app does and how to test
  the sync spike;
- [CLAUDE.md](CLAUDE.md): the rules for writing code here.

## 1. Install these first

| Tool | Version | Notes |
| --- | --- | --- |
| [Laravel Herd](https://herd.laravel.com/windows) | PHP 8.4 or later | Serves the back office at `http://techpos-mvp.test` and provides `php` and `composer`. |
| PostgreSQL | 17 | Windows installer. Keep the `postgres` password. |
| Node.js | 22.13 or later | |
| pnpm | 10 | `corepack enable`, then `corepack prepare pnpm@10 --activate`. Never npm or yarn. |
| Docker Desktop | current | WSL 2 backend. Runs PowerSync. |
| Android Studio | current | For the SDK, the emulator and building the app (section 5). |
| Git for Windows | current | Includes Git Bash and `openssl`. |

## 2. The server (one time)

1. **Install the packages:**

   ```powershell
   pnpm install
   cd apps\platform
   composer install
   copy .env.example .env
   php artisan key:generate
   ```

2. **Create the databases.** The app connects as a normal role, never as `postgres`:
   PostgreSQL superusers skip row-level security, so the tenant tests would mean nothing.

   ```powershell
   & "C:\Program Files\PostgreSQL\17\bin\psql.exe" -U postgres -c "CREATE ROLE techpos LOGIN PASSWORD 'choose-one';"
   & "C:\Program Files\PostgreSQL\17\bin\psql.exe" -U postgres -c "CREATE DATABASE techpos OWNER techpos;"
   & "C:\Program Files\PostgreSQL\17\bin\psql.exe" -U postgres -c "CREATE DATABASE techpos_test OWNER techpos;"
   ```

   Put the password in `apps/platform/.env` as `DB_PASSWORD`. The tests use `techpos_test`
   (set in `phpunit.xml`).

3. **Build the tables and the back office:**

   ```powershell
   php artisan migrate
   pnpm run build
   ```

4. **Check it works:** `composer test` (Pint, Larastan and the Pest tests). Then open
   `http://techpos-mvp.test`, create your business, and add a shop, products and prices.

## 3. PowerSync (one time)

Follow [infra/powersync/README.md](infra/powersync/README.md), "One-time setup". In short:

1. turn on logical replication in PostgreSQL and allow the Docker network in `pg_hba.conf`;
2. run `infra\powersync\setup-windows.ps1` in an admin PowerShell (roles, publication, storage
   database);
3. make a signing key and put `POS_SYNC_PRIVATE_KEY`, `POS_SYNC_KEY_ID` and `POWERSYNC_AUDIENCE`
   in `apps/platform/.env`;
4. `php artisan pos:powersync-config`, copy `infra/powersync/.env.example` to `.env` with the two
   passwords, then `docker compose up -d` in `infra/powersync`.

`POWERSYNC_URL` depends on where the app runs: see section 4.

## 4. Server addresses: emulator or real device

The till app needs two addresses: the API, which you type on the Register screen, and PowerSync,
which the server hands to the app from `POWERSYNC_URL` in `apps/platform/.env`. They depend on
where the app runs:

| | Android emulator (recommended) | Real tablet or phone on Wi-Fi |
| --- | --- | --- |
| `POWERSYNC_URL` in `.env` | `http://10.0.2.2:8080` | `http://<PC Wi-Fi IP>:8080` |
| Start the API with | `composer dev` (or `php artisan serve --port=8000`) | `php artisan serve --host=0.0.0.0 --port=8000` |
| Server address on Register (the emulator's is filled in; for a device set `EXPO_PUBLIC_API_URL`, see `apps/pos-mobile/.env.example`) | `http://10.0.2.2:8000` | `http://<PC Wi-Fi IP>:8000` |
| Changes with the Wi-Fi network? | No: `10.0.2.2` is always this PC | Yes: check `ipconfig` each time |

After changing `POWERSYNC_URL`, run `php artisan config:clear`. A device keeps the address it
registered with, so after a change of address, sign it out (More → Sign out this till) and
register it again. If it can no longer reach the server, deactivate it in the back office under
Settings → Devices.

On a real device, Windows Firewall asks to allow PHP, Docker and Node on private networks the
first time: allow them. To stop the PC's address changing on a network you use often, reserve it
in the router's DHCP settings.

## 5. Android build tools (one time)

1. **Install Android Studio.** In **SDK Manager → SDK Tools**, tick **Show Package Details**,
   then install:
   - **CMake 4.1.2** (or any 3.31 or later): the default 3.22.1 fails on Windows with
     `ninja: error: manifest 'build.ninja' still dirty after 100 tries`, because its ninja cannot
     handle the long paths under `node_modules\.pnpm`;
   - **Android SDK Command-line Tools (latest)**.

2. **Tell Windows where the SDK and Java are**, then close and reopen VS Code and all terminals:

   ```powershell
   [Environment]::SetEnvironmentVariable('ANDROID_HOME', "$env:LOCALAPPDATA\Android\Sdk", 'User')
   [Environment]::SetEnvironmentVariable('JAVA_HOME', 'C:\Program Files\Android\Android Studio\jbr', 'User')
   $p = [Environment]::GetEnvironmentVariable('Path', 'User')
   [Environment]::SetEnvironmentVariable('Path', "$p;$env:LOCALAPPDATA\Android\Sdk\platform-tools", 'User')
   ```

   Check: `adb version` and `java -version` both print a version.

3. **Turn on long paths** (admin PowerShell, then restart the PC):

   ```powershell
   New-ItemProperty -Path 'HKLM:\SYSTEM\CurrentControlSet\Control\FileSystem' -Name LongPathsEnabled -Value 1 -PropertyType DWORD -Force
   ```

4. **Create the native project and point it at the new CMake:**

   ```powershell
   cd apps\pos-mobile
   pnpm exec expo prebuild --platform android
   ```

   Then create `apps\pos-mobile\android\local.properties` with:

   ```text
   sdk.dir=C\:/Users/<you>/AppData/Local/Android/Sdk
   cmake.dir=C\:/Users/<you>/AppData/Local/Android/Sdk/cmake/4.1.2
   ```

   `android/` is generated and ignored by git. If you delete it or run
   `expo prebuild --clean`, create `local.properties` again.

5. **Create the emulators** in **Device Manager → +**, with the API 36 "Google Play Intel x86_64
   Atom" system image:
   - **Medium Tablet**, RAM 3 GB under Additional settings: the rail and the cart pane;
   - **Small Phone**: the 360 dp phone layout.

   Optionally add one on API 29 (Android 10), the version on the G-Tab S20 test tablet.

## 6. Build and install the till app

You only rebuild when a native package changes (anything added to `apps/pos-mobile` that has
Android code, or a change to `app.json` plugins). JavaScript changes reach the app through Metro
without a rebuild.

**On the emulator.** Start the emulator from Device Manager, then:

```powershell
cd apps\pos-mobile
pnpm exec expo run:android
```

It builds for the emulator only, installs the app, starts Metro and opens it. The first build
takes 10 to 30 minutes.

**On a real device with a USB cable.** Turn on Developer options (tap Build number 7 times) and
USB debugging, connect the cable, accept the prompt, check `adb devices`, then run the same
command.

**On a real device without a cable.** Build an APK for ARM devices and install it over Wi-Fi:

```powershell
cd apps\pos-mobile\android
.\gradlew.bat assembleDebug "-PreactNativeArchitectures=arm64-v8a,armeabi-v7a"
cd app\build\outputs\apk\debug
pnpm dlx serve -l 5000
```

Open `http://<PC Wi-Fi IP>:5000` in Chrome on the device, download `app-debug.apk`, and install
it (allow installs from Chrome). Keep the quotes around the `-P` argument: PowerShell reads the
comma otherwise.

**With EAS (Expo's cloud build).** `pnpm dlx eas-cli@latest build --profile development
--platform android`. Free accounts can wait an hour or more in the queue.

A build signed on this PC cannot install over one signed by EAS, or the other way round.
Uninstall the old app first; the device then has to register again.

## 7. Every day

Open three terminals:

```powershell
# 1. PowerSync (Docker Desktop must be running)
cd infra\powersync
docker compose up -d

# 2. API on port 8000, the queue worker and the back office's Vite server
cd apps\platform
composer dev

# 3. Metro for the till app
cd apps\pos-mobile
pnpm start
```

`composer dev` serves the API on `127.0.0.1:8000`, which is enough for the emulator. For a real
device, first start `php artisan serve --host=0.0.0.0 --port=8000` in its own terminal, then
`composer dev`: its own server then moves to port 8001, which nothing uses.

The back office is at `http://techpos-mvp.test` through Herd. Open the ZimOrbit app on the
emulator or device; if its launcher does not find Metro, enter `http://10.0.2.2:8081` on the
emulator, or `http://<PC Wi-Fi IP>:8081` on a device.

**After pulling changes:**

- `pnpm install` and `composer install` when the lock files changed;
- `php artisan migrate`;
- when `infra/powersync/publication.sql` or `sync-config.yaml` changed: run
  `psql -U postgres -d techpos -f infra/powersync/publication.sql`, then
  `docker compose restart powersync` in `infra/powersync`;
- `pnpm start --clear` when Metro shows stale code;
- rebuild the app (section 6) when native packages changed.

**Demo data.** To test by hand with two weeks of made-up trade, use a business with no products or
sales, USD as its base currency, ZWG and ZAR on, not registered for VAT, with an owner, a cashier
and a registered till (`POS1` unless you pass `--till`):

```powershell
cd apps\platform
php artisan demo:fill <business id>
```

It runs only where `APP_ENV` is `local` or `testing`. It turns on the till's customers, store
credit, accounts, shifts and expenses for that business, and leaves today empty. It sets the app's
clock to each past day while it runs, so the audit log shows those days too. A second run adds
nothing. `python scripts/demo-expected.py` prints what the back office should show, worked out
from the same data without the app's code: a difference is a bug in one of them, so never change
one to match the other.

## 8. Checks before committing

```powershell
cd apps\platform
composer test              # Pint, Larastan, Pest

cd ..\..
pnpm test                  # @pos/core, @pos/tokens and the till app

cd apps\pos-mobile
pnpm types:check
pnpm check
```

`composer ci:check` in `apps/platform` runs everything CI runs, including the audits.

## 9. When something goes wrong

| What you see | What to do |
| --- | --- |
| `Cannot find native module 'Expo…'`, or `Cannot read property 'ErrorBoundary' of undefined` on opening the app | The installed app is older than the JavaScript: a native package was added. Rebuild and reinstall (section 6). |
| `ninja: error: manifest 'build.ninja' still dirty after 100 tries` | CMake 3.22.1 is in use. Install a newer CMake and set `cmake.dir` (section 5, steps 1 and 4), delete the `android\.cxx` folders under `node_modules\.pnpm`, and build again. |
| `Missing argument in parameter list` when running `gradlew.bat` | Put quotes around `"-PreactNativeArchitectures=arm64-v8a,armeabi-v7a"`. |
| `INSTALL_FAILED_UPDATE_INCOMPATIBLE` | The installed app was signed elsewhere (EAS or another PC). Uninstall it first. |
| Register works but nothing syncs | Check `POWERSYNC_URL` matches section 4, run `php artisan config:clear`, register the device again, and check `docker compose logs -f powersync`. |
| The device cannot reach the API | Same Wi-Fi as the PC? API started with `--host=0.0.0.0`? Firewall allowing PHP on private networks? Try `http://<PC Wi-Fi IP>:8000` in the device's browser. |
| `pnpm add` or `expo install` hangs | Metro is holding `node_modules`. Stop `pnpm start` first. |
| `EBADF: bad file descriptor` on `rmdir` or `unlink`, or "The handle is invalid" when deleting | A security program's file filter is refusing some deletes. In each terminal, before the command: `$env:NODE_OPTIONS="--require=C:/path/to/techpos-mvp/scripts/retry-deletes.cjs"`, which retries them. The lasting fix is to exclude the project folder in that program. |
| A red error box that stays after a fix | The app's error list keeps old warnings. Press `r` in the Metro terminal to reload, then see whether it comes back. |
| The emulator is very slow | Check Windows Hypervisor Platform is on (`emulator -accel-check` in the SDK's `emulator` folder) and give the emulator less RAM than your PC has free. |
