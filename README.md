# DigiFox Pro Solutions website

Source of **https://digifoxprosolutions.com/** (hosted on Hostinger).

- `public_html/` mirrors the website's `public_html` folder for the files kept here.
  Files kept so far: `index.html`, `our-services/index.html`, `quiz/index.html`, `quiz/send.php`, `js/quiz.js`,
  `privacy-policy/index.html`, `js/cookie-consent.js` and the PDF Store in `pdf-store/`.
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

## PDF Store (`/pdf-store/`)
An ads-only landing page: not in the site menu and marked `noindex`. Share
https://digifoxprosolutions.com/pdf-store/ in ads (add UTM tags, e.g. `?utm_source=meta&utm_campaign=pdf`).
- **Products and prices** are in `public_html/pdf-store/lib.php` (`PRODUCTS`). The page reads its prices from
  there, and the customer is charged exactly that price, so change prices only there.
- **The files** go in `~/pdf-store-files/` on the server (hPanel → File Manager, one level *above*
  `public_html`), named as in `PRODUCTS` (plus `free-sample.pdf` for the free sample). They are not
  public: buyers get a signed download link that works for 7 days.
- **Flow:** Buy → name/email/phone (+ "Email me the PDF too") → Razorpay popup (UPI, cards, net banking) →
  the server checks Razorpay's signature → Download button + "Send to my email".
  info@ gets an email for every sale. Each paid order is saved as `~/pdf-store-orders/<order id>.json`;
  free-sample emails are listed in `~/pdf-store-orders/free-sample-requests.csv`.
- **Saving the Razorpay keys without GitHub:** open https://digifoxprosolutions.com/pdf-store/setup.php,
  click "Email me a setup code" (it goes to info@), then enter the code with the Key ID and Key Secret. The keys
  are checked with Razorpay and saved to `~/.digifox-razorpay`. Use it again later to switch to the live keys.
- **Webhook (recommended):** Razorpay Dashboard → Webhooks → URL
  `https://digifoxprosolutions.com/pdf-store/webhook.php`, event `order.paid`, secret = `RAZORPAY_WEBHOOK_SECRET`.
  It records the sale and sends the email even if the buyer closes the page right after paying.
- Ads tracking: Meta Pixel `InitiateCheckout`, `Purchase` (with value in INR) and `Lead` (free sample);
  GA4 `begin_checkout`, `purchase` and `generate_lead`.
