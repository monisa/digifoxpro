# DigiFox Pro Solutions website

Source of **https://digifoxprosolutions.com/** (hosted on Hostinger).

- `public_html/` mirrors the website's `public_html` folder for the files kept here.
  Files kept so far: `index.html`, `our-services/index.html`, `quiz/index.html`, `quiz/send.php`, `js/quiz.js`,
  `privacy-policy/index.html`, `js/cookie-consent.js`, client sites in `client/` (e.g. `client/archana-fitness/v1/`, `v2/`, `v3/`, `v4/`, with a versions page at `client/archana-fitness/`) and the PDF Store in `store/pdf/` (old `pdf-store/` URLs forward there).
- When a change under `public_html/` is merged into `main`, the **Publish website** GitHub
  Action uploads those files (and only those) to Hostinger. It first backs up each old file to
  `~/website-backups/<date-time>/` on the server, and stops instead of overwriting a page that
  was edited on the server in the meantime. After each upload it records the published pages'
  fingerprints in `~/website-backups/published.sha256` on the server, which the next publish
  checks against (`live-base.sha256` is only a fallback for pages not recorded there yet). It then checks the live pages for the tracking tags.
- The CRM at crm.digifoxprosolutions.com lives in the separate `digi-crm` repository and is
  never touched by this one.

## One-time setup
Repository **Settings → Secrets and variables → Actions → New repository secret**:
- `HOSTINGER_HOST`: the SSH IP from hPanel → Advanced → SSH Access
- `HOSTINGER_PASSWORD`: the SSH password (or `HOSTINGER_SSH_KEY`: a private key)
- `INFO_MAIL_PASSWORD`: the password of the info@digifoxprosolutions.com mailbox. The quiz
  mailer (`quiz/send.php`) sends through Hostinger SMTP with it, so its emails are signed and
  don't land in spam. Each publish writes it to `~/.digifox-smtp-password` on the server (outside
  `public_html`); without it the quiz emails fall back to PHP `mail()`.

- `RAZORPAY_KEY_ID`, `RAZORPAY_KEY_SECRET` (and optionally `RAZORPAY_WEBHOOK_SECRET`): the PDF Store's
  Razorpay API keys. Use the **test** keys (`rzp_test_…`) to try it with no real money, then replace them
  with the **live** keys (`rzp_live_…`) and publish again. Each publish writes them to `~/.digifox-razorpay`.

Optional variables: `HOSTINGER_USER` (u311568037), `HOSTINGER_PORT` (65002),
`WEBSITE_ROOT` (domains/digifoxprosolutions.com/public_html).

## Cookie notice
`public_html/js/cookie-consent.js` shows an Accept / Decline notice; Decline switches off GA4
(consent mode denied), the Meta Pixel (consent revoked) and Clarity (not loaded). The policy is at
`public_html/privacy-policy/index.html`; "Cookie settings" in every footer reopens the notice.

## Tracking (inside every page's `<head>`)
Google Analytics `G-JCKWC42TF9` · Microsoft Clarity `w8uxl1npqn` · Meta Pixel `2137139433844948`

## PDF Store (`/store/pdf/`)
An ads-only landing page: not in the site menu and marked `noindex`. Share
https://digifoxprosolutions.com/store/pdf/ in ads (add UTM tags, e.g. `?utm_source=meta&utm_campaign=pdf`).
- **Products and prices** are in `public_html/store/pdf/lib.php` (`PRODUCTS`). The page reads its prices from
  there, and the customer is charged exactly that price, so change prices only there.
- **The files:** upload them on `https://digifoxprosolutions.com/store/pdf/setup.php` (section 2) after unlocking it
  with the emailed code. They are saved in `~/pdf-store-files/` under the names in `PRODUCTS`, outside `public_html`
  (never commit them: this repository is public). The bundle ZIP is built automatically from the single PDFs.
  Buyers get a signed download link that works for 7 days.
- **Page previews:** each product card shows pages 1 and 2 of its PDF in a slider. They are drawn from the uploaded
  PDFs on setup.php (section 3, "Make the page previews"; it also runs by itself after an upload) and saved as JPEGs
  in `~/pdf-store-previews/`, served by `preview.php`. Until a product has them, its card shows the coloured cover.
- **Old address:** `/pdf-store/` only holds small files that forward to `/store/pdf/` (the page redirects with its
  UTM tags; old download links and the old webhook URL keep working).
- **Flow:** Buy → name/email/phone (+ "Email me the PDF too") → Razorpay popup (UPI, cards, net banking) →
  the server checks Razorpay's signature → Download button + "Send to my email".
  info@ gets an email for every sale. Each paid order is saved as `~/pdf-store-orders/<order id>.json`.
- **Saving the Razorpay keys without GitHub:** open https://digifoxprosolutions.com/store/pdf/setup.php,
  click "Email me a setup code" (it goes to info@) and enter the code to unlock the page for 30 minutes. Then enter the
  Key ID and Key Secret: they are checked with Razorpay and saved to `~/.digifox-razorpay`. Use it again to switch keys.
- **Webhook (recommended):** Razorpay Dashboard → Webhooks → URL
  `https://digifoxprosolutions.com/store/pdf/webhook.php`, event `order.paid`, secret = `RAZORPAY_WEBHOOK_SECRET`.
  It records the sale and sends the email even if the buyer closes the page right after paying.
- Ads tracking: Meta Pixel `InitiateCheckout` and `Purchase` (with value in INR); GA4 `begin_checkout` and `purchase`.
- **Meta Conversions API:** each paid order is also sent to Meta from the server (Graph API `GRAPH_VERSION` in
  `lib.php`, pixel `META_PIXEL_ID`), once per order, with the same event ID as the browser pixel
  (`purchase-<order id>`) so Meta counts it once. Email, phone and name are SHA-256 hashed; IP, user agent and the
  `_fbp`/`_fbc` cookies are sent as they are. Buyers who chose "Decline" in the cookie notice are not sent. The token
  is saved on setup.php (section 4) into `~/.digifox-meta-capi`; a test event code can be added while checking in
  Events Manager → Test events. Errors are kept in the order file as `capi_error`.
