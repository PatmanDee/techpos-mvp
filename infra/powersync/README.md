# Local PowerSync (Stage 2.5 spike)

Self-hosted PowerSync in Docker, reading the `techpos` database on this machine
([ADR 0012](../../docs/adr/0012-sync-spike-server-side.md)). Devices download through it and
upload to `POST /api/v1/sync/upload`.

## One-time setup

You need admin rights for steps 1 and 2.

**Shortcut for steps 2 and 3:** once `.env` has the two passwords (step 5) and the
`techpos` database is migrated (`php artisan migrate` in `apps/platform`), run this in an
admin PowerShell from the repository root. It asks for the `postgres` password and skips
anything already done:

```powershell
powershell -ExecutionPolicy Bypass -File infra\powersync\setup-windows.ps1
```

1. **Install Docker Desktop** (WSL 2 backend) and start it.

2. **Turn on logical replication in PostgreSQL 17.** In an admin PowerShell:

   ```powershell
   & "C:\Program Files\PostgreSQL\17\bin\psql.exe" -U postgres -c "ALTER SYSTEM SET wal_level = logical;"
   Restart-Service postgresql-x64-17
   & "C:\Program Files\PostgreSQL\17\bin\psql.exe" -U postgres -c "SHOW wal_level;"   # logical
   ```

   The container connects from the Docker network, not from 127.0.0.1. Add this line to
   `C:\Program Files\PostgreSQL\17\data\pg_hba.conf`, then restart the service again:

   ```text
   host    all    powersync_role,powersync_storage_user    172.16.0.0/12    scram-sha-256
   ```

   `listen_addresses` must be `'*'` in `postgresql.conf` (the Windows installer's default).
   If the connection still fails, allow inbound TCP 5432 from the WSL/Docker network in
   Windows Firewall.

3. **Create the PowerSync roles, publication and storage database.** Choose two new
   passwords:

   ```powershell
   cd infra\powersync
   & "C:\Program Files\PostgreSQL\17\bin\psql.exe" -U postgres -d techpos -v source_password='...' -v storage_password='...' -f setup.sql
   ```

4. **Create a sync signing key** (Git Bash, from the repository root):

   ```bash
   openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 | base64 -w0
   ```

   Put the output in `apps/platform/.env` as `POS_SYNC_PRIVATE_KEY=...`. Also set:

   ```text
   POS_SYNC_KEY_ID=techpos-sync-1
   POWERSYNC_AUDIENCE=techpos-powersync
   POWERSYNC_URL=http://<this PC's Wi-Fi IP>:8080
   ```

   `POWERSYNC_URL` is what the phone connects to, so it must be this PC's address on the
   Wi-Fi network (`ipconfig`), not `localhost`. On the Android emulator use
   `http://10.0.2.2:8080` instead ([SETUP.md](../../SETUP.md), section 4).

5. **Write the PowerSync config and environment:**

   ```powershell
   cd apps\platform
   php artisan pos:powersync-config
   cd ..\..\infra\powersync
   copy .env.example .env    # then put the two passwords from step 3 in it
   ```

6. **Start PowerSync and check it can reach the database:**

   ```powershell
   docker compose up -d
   docker compose logs -f powersync
   docker compose run --rm powersync test-connection   # if the logs show connection errors
   ```

## After changes

- New synced table: add its stream to `sync-config.yaml` and the table to both lists in
  `publication.sql` (`SyncStreamsTest` fails until they match), then run
  `psql -U postgres -d techpos -f publication.sql` (or `setup-windows.ps1` again) and
  `docker compose restart powersync`.
- Changed streams only: `docker compose restart powersync`. PowerSync re-reads
  `sync-config.yaml` and devices download the new rows on their next connect.
- New signing key: run `php artisan pos:powersync-config` again and restart PowerSync.
- `php artisan migrate:fresh` on the `techpos` database drops and recreates the tables, which
  removes them from the publication and the grants. Run `publication.sql` again afterwards.
  Tests use `techpos_test` and are not affected.
- PowerSync keeps a replication slot in PostgreSQL (`powersync_…`). While the container is
  stopped, PostgreSQL keeps the change log (WAL) it has not read yet, so it grows with every
  change to the database. Keep PowerSync running while you work, and if you stop using it for
  a long time, drop the slot: `SELECT pg_drop_replication_slot(slot_name) FROM
  pg_replication_slots WHERE slot_name LIKE 'powersync_%';` (as `postgres`). PowerSync makes
  a new one and copies the tables again on its next start.
