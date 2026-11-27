# FDMS notes from a community SDK (UNOFFICIAL)

- Source: https://zimrasdk.com/docs, read 2026-11-27. Publisher: the community open-source SDK
  "zimra-fdms" (MIT). Its footer says it is "not affiliated with or endorsed by" ZIMRA.
- It cites no official FDMS API document or version.
- ZIMRA's test Swagger UI (https://fdmsapitest.zimra.co.zw/swagger/index.html) does not publish
  a readable spec: the page loads the default Swagger "Petstore" demo.
- **Nothing here is authoritative.** Use it as a map of what to confirm in ZIMRA's official FDMS
  API document, which must be placed in this folder before the fiscal module is built (Stage 9).

## Claims to confirm, and why they matter to us

| Topic | What the SDK says | Impact on our design |
|---|---|---|
| Tax rounding | "Tax is computed per line in cents and rounded per line, as FDMS does." The receipt tax summary groups lines by tax ID. | **Conflicts with ADR 0002/0009**, which compute tax per category on the total and allocate it. Per-line rounding can differ by a cent (three USD 0.10 lines: 0.03 per line versus 0.04 on the total). The money kernel and `test-vectors/cart.json` must follow whatever FDMS actually validates. |
| Payments | Payments "must sum exactly to the receipt total" (error RCPT021). Each payment has `moneyTypeCode` (Cash, Card, MobileWallet, Coupon, Credit, BankTransfer, Other) and `paymentAmount`. There is no change field. | Each tender is reported converted into the receipt currency, with cash reported net of change. Rounding lines and method surcharges must be receipt lines (line types are Sale or Discount), so that lines = total = payments. Our model stores converted amounts, so this mapping is possible. |
| Currency | One currency per receipt (e.g. USD or ZWG). The docs say nothing about foreign-currency tenders or change. | Matches "one transaction currency per sale". ZAR tenders appear only as converted amounts. Confirm. |
| Totals | RCPT020: the total must equal the lines (plus tax when prices are tax-exclusive). | The receipt total must equal our sale total including rounding and surcharge lines. |
| Tax IDs | Each line carries taxID, taxPercent (null = exempt) and taxCode from `getConfig().applicableTaxes` (taxID, taxName, taxPercent, validFrom, validTill). | TAX-07: the FDMS config is the source of truth for tax rates on fiscal devices. Map our tax categories to FDMS taxIDs. |
| Offline | Devices sign and number receipts at the time of sale. FDMS allows a "72-hour grace window" to submit them; later submissions are refused. | Largely answers spec question Q1 (device-side signing is possible). **A fiscal till must sync within 72 hours**, which is stricter than our general 7-day offline limit (ADR 0006). |
| Fiscal day | States: Opened, CloseInitiated, Closed, CloseFailed. Close is asynchronous. `taxPayerDayMaxHrs` comes from getConfig. | FIS-03: fiscal day open and close aligned with shifts, within the maximum hours. |
| Counters | `receiptCounter` restarts at 1 each day; `receiptGlobalNo` runs for the device's lifetime; both strictly sequential (RCPT011, RCPT012). | Separate from our receipt numbers (`HRE1-POS2-000153`); one fiscal sequence per device. |
| Hash chain | `previousReceiptHash` = base64 SHA-256 of the previous receipt's signing string (omitted for the day's first receipt). | Receipts must be signed in order on the device; no gaps or reordering. |
| Dates | `receiptDate` is local time without timezone, never earlier than the previous receipt (RCPT030); warning if ahead of server time (RCPT031). | A wrong device clock can block later receipts. Our clock-skew flag (ADR 0006) matters even more for fiscal tills. |
| Signature | ECDSA P-256 with SHA-256, base64 DER, over a canonical string: deviceID, receipt type, currency, global number, date, total in cents, taxes, previous hash. | The private key lives in the Android Keystore or iOS Keychain (spec 5.4). The exact separators must come from the official document. |
| Credit notes | `creditDebitNote` references the original (receiptID, deviceID, receiptGlobalNo, fiscalDayNo). | RET-07. Rules on same currency, time limits and caps are not stated; confirm. |
| QR code | qrUrl + device ID (10 digits) + date (ddMMyyyy) + global number (10 digits) + the first 16 hex characters of the MD5 of the signature. | RCP-07 receipt layout. |
| Certificates | Registration uses a single-use activation key from the ZIMRA portal; `certificateValidTill` comes from getConfig; DEV02 warns of expiry; renew outside an open fiscal day. | FIS-09. |
| TIN / VAT formats | **Not stated.** Buyer fields: buyerRegisterName, buyerTradeName, vatNumber, buyerTIN, buyerContacts, buyerAddress. | Keep the configurable digits-only check (TIN 10, VAT 9) until the official document confirms the format. |
