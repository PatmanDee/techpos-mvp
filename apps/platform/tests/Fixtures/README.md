# Test fixtures

- `sync-test-key.pem`: an RSA key made only for `tests/Feature/Sync/SyncTokenTest.php`. It is
  not a secret and must never be used as `POS_SYNC_PRIVATE_KEY` anywhere. It is a file rather
  than generated per run because PHP on Windows often cannot generate RSA keys
  (`openssl_pkey_new` needs an `openssl.cnf`).
