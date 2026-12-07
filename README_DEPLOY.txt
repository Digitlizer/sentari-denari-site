SENTARI | denari website, Phase 1 build (Dec 7, 2026)
=====================================================
STAGING ONLY. Pamela has not authorized a public launch. Do NOT upload these files to the live public_html.

1. In Hostinger hPanel create a subdomain: preview.sentariconsulting.com
2. Upload and extract this zip into the subdomain's folder.
3. Copy from the live site into the subdomain folder: the /images folder and the favicon files
   (favicon.ico, favicon.svg, favicon-96x96.png, apple-touch-icon.png, site.webmanifest).
4. Password-protect the subdomain folder (hPanel > Advanced > Password Protect Directories).
   robots.txt in this zip blocks search engines. Remove it only at go-live.
5. Create the folder /home/u180289691/domains/sentariconsulting.com/private  (outside public_html)
   It holds the acceptance log, consent log and config.php (MailerLite key, guide URL).
6. Store is in PREVIEW mode: no payments. Buy buttons record the acknowledgment only.
   Switch to Paddle sandbox later in professional.html (window.SENTARI_STORE).

Pages: index, solutions, essentials, professional, enterprise, compare, consulting, academy,
resources, about, contact, 5 policy pages (marked DRAFT), services.html (redirects to consulting).
Forms post to /php/form-handler.php. Checkout acknowledgment posts to /php/accept.php.
