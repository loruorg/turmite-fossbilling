# Turmite for FOSSBilling

Payment adapter for FOSSBilling 0.8.9 and later. It sends the client to an invoice of a Turmite server and pays the FOSSBilling invoice when a signed
IPN arrives. The files in `Turmite/` are the root of the zip, because FOSSBilling unpacks it into `library/Payment/Adapter/Turmite/`.

- `Turmite/Turmite.php` has the class that FOSSBilling loads: settings, payment page (`getHtml`) and IPN (`processTransaction`). FOSSBilling
  lists each `.php` file in that folder as an adapter, so all other classes are in `src/`.
- `Turmite/src/Decision.php` decides what an IPN changes. It has no side effects, so `tests/unit.php` covers it.
- `Turmite/src/InvoiceUpdater.php` applies the decision under a MySQL lock. Each step can run again after an error.
- `ipn.php` of FOSSBilling saves each IPN as a transaction and uses the code of an exception as the HTTP status. On PHP-FPM it answers 200
  first, so the adapter tries a failed IPN again by itself.
- The merchant can process a saved IPN again later, so the time in the signature is compared with the time when the IPN arrived.
- The Turmite invoices are in the table `extension_meta`. The adapter makes no tables.
- The directory accepts at most 5 MiB, one `icon.svg` and the keys of the manifest schema in
  [PACKAGING.md](https://github.com/FOSSBilling/api/blob/main/services/api/src/services/extensions/v2/PACKAGING.md).

## Test

- `php tests/unit.php`
- `php-cs-fixer check --diff`
- `tests/phpstan.sh DIR`, where DIR has a FOSSBilling checkout with its packages (`composer install`)
- End to end, on a Linux host with Docker and Node:

  ```sh
  ./build.sh
  cd tests/e2e
  npm install && npx playwright install chromium
  ./turmite-testbed up
  ./shop.sh up && ./shop.sh deploy
  node run.mjs
  ./shop.sh down && ./turmite-testbed down
  ```

## Release

1. Set the version in `Turmite/manifest.json`.
2. Push to `main` and wait for CI.
3. `git tag v1.2.3 && git push origin v1.2.3`. The release workflow attaches `turmite.zip` to the GitHub release.
4. Add the release in the FOSSBilling extension directory with the URL of the zip.
