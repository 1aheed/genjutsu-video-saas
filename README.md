<p align="center"><img src="assets/banner.png" alt="genjutsu-video-saas banner with the create page of the app"></p>

# genjutsu-video-saas

A small PHP + SQLite app that lets people restyle videos with the Genjutsu model (Restyle) from Higgsfield and pay with credits. It has a landing page, Google sign-in, Stripe checkout, a user panel and an admin panel.

[![License: MIT](https://img.shields.io/github/license/1aheed/genjutsu-video-saas)](LICENSE)
![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-777bb4)
![SQLite](https://img.shields.io/badge/database-SQLite-003b57)

> Unofficial. This project is not affiliated with, endorsed by or connected to Higgsfield. Genjutsu and Higgsfield are trademarks of their owners. You need your own Higgsfield API key, Google OAuth keys and Stripe account.

## Features

- One model only: Genjutsu Restyle. Upload a clip, pick a style, optionally add character images and a short note.
- Credits system: price per second for 480p, 720p and 1080p, credit packs, full credit history.
- Credits are taken when a job starts and returned automatically if it fails.
- Stripe Checkout for buying credits. Credits are only added from a verified payment, once per payment.
- Google sign-in (OAuth with PKCE). No passwords.
- Admin panel: users (add or remove credits, block, make admin), jobs, payments and all settings and API keys.
- Plain PHP with SQLite. No Composer, no build step, no database server.
- Safe defaults: CSRF tokens, strict Content-Security-Policy, signed upload links, uploads deleted after each job.

![Landing page, credits page and admin panel of the app](assets/readme-1.png)

## Screenshots

**Landing page**

The public page shows what the model does and your real credit packs.

![Landing page of the app](assets/screenshot-1.png)

**Create a video**

Pick a file and a style. The page shows the credit cost before you press the button.

![Create page with a video selected](assets/screenshot-2.png)

**My videos**

Jobs show their status. A finished video can be watched and downloaded.

![My videos page with a finished and a running job](assets/screenshot-3.png)

The screenshots were taken with the local test service (see "Try it without spending money" below), so the style list and the result video are demo data, not real Higgsfield output. The demo clip is a short animation drawn for this repo: a person holding a mug, and the same motion in an anime look. It only shows the idea of a restyle.

## Quick start

You need PHP 8.1 or newer with the `pdo_sqlite`, `curl` and `mbstring` extensions. Check with `php -v` and `php -m`.

1. Download the code and go into the folder:

   ```bash
   git clone https://github.com/1aheed/genjutsu-video-saas.git
   cd genjutsu-video-saas
   ```

2. Create your local config file:

   ```bash
   cp config.local.example.php config.local.php
   ```

   Open `config.local.php` and put your own Google email in `admin_emails`, for example `['me@gmail.com']`. Set `app_url` to the address where the app runs (`http://localhost:8000` is right for the next step).

3. Start the built-in PHP server:

   ```bash
   php -S localhost:8000
   ```

4. Open http://localhost:8000. You should see the landing page. The `data/` folder and the SQLite database are created on first run.

5. Create Google OAuth keys (Google Cloud Console, "OAuth client ID", type "Web application") and add this redirect URI: `http://localhost:8000/auth.php?a=callback`. Sign in with the email you put in `admin_emails`, open **Admin > Settings** and fill in the Google, Higgsfield and Stripe keys.

6. For Stripe, add a webhook that points to `/webhook.php` on your site for the event `checkout.session.completed` and paste its signing secret into Settings. On your own computer you can forward events with the Stripe CLI.

Real jobs need a public HTTPS address, because the video service downloads your upload from your server. On a normal PHP host, put the files in the web folder, set `app_url` to your real address and add a cron job that runs every minute:

```bash
php /path/to/cron.php
```

## Usage

1. Sign in with Google and open **Credits** to buy a pack (or add credits to a user in **Admin > Users**).
2. Open **Create**, choose an MP4 or MOV (4 to 30 seconds), pick a style, choose a resolution and press **Make video**.
3. Open **My videos**. The status changes from "In queue" to "Rendering" to "Ready". Press **Download** when it is ready.

Cost is `ceil(seconds, max 30) x credits per second`. A 6.2 second clip at 720p with the default rate of 8 costs 56 credits.

**Try it without spending money**

The repo includes a small stand-in for the Higgsfield API. In a second terminal run:

```bash
php -S 127.0.0.1:8081 tests/mock-higgsfield.php
```

Then in **Admin > Settings** set the API address to `http://127.0.0.1:8081` and use any key ID and secret. Jobs finish after two status checks. A note containing the word `fail` or `nsfw` makes the mock fail the job, so you can see the refund.

**Run the tests**

```bash
php tests/run-tests.php
```

The tests start the mock service and a local PHP server, then check pricing, the video length reader, credits, Stripe signatures and webhook replay, job success, failure and refund, upload checks and login protection. No real keys are used.

**Security notes**

- Apache: `.htaccess` files already block `data/` and `config.local.php`.
- Nginx: add `location ^~ /data/ { deny all; }` and `location = /config.local.php { deny all; }`.
- Use HTTPS in production. Secrets are stored in the SQLite file inside `data/`, so keep that folder private and back it up.
- Uploaded videos are limited by PHP settings. `.user.ini` raises them for PHP-FPM hosts. If uploads fail, raise `upload_max_filesize` and `post_max_size` in your PHP settings.

![The three steps: upload and pick a style, check the cost, watch and download](assets/readme-2.png)

## Project structure

```text
.
├── index.php               landing page
├── app.php                 user panel (create, my videos, credits)
├── api.php                 JSON actions: create job, job status, download, checkout
├── auth.php                Google sign-in and sign-out
├── admin.php               admin panel (overview, users, jobs, payments, settings)
├── webhook.php             Stripe webhook
├── cron.php                moves jobs forward and deletes old videos
├── config.php              shared code: database, settings, credits, Stripe, Higgsfield
├── config.local.example.php
├── static/                 app.css and app.js
├── tests/                  run-tests.php and mock-higgsfield.php
├── data/                   created at runtime: SQLite file, uploads, videos
└── assets/                 images used in this README
```

## Customize

- **Name, prices, packs and limits:** **Admin > Settings**. Credits per second for 480p, 720p and 1080p, credit packs (`Name | credits | price`), welcome credits, upload size, running jobs per user and how long videos are kept.
- **Pause the site:** tick "Pause new jobs" in Settings.
- **Colors and layout:** edit the variables at the top of `static/app.css`.
- **Landing page text:** edit `index.php`.
- **Different admins:** add emails to `admin_emails` in `config.local.php`, or use **Make admin** in Admin > Users.

Check your own margin: the model provider charges per second of source video and by resolution, so set credit prices that cover that cost.

![Admin Settings changing the site name and credit rates, before and after](assets/readme-3.png)

## 🚀 Deploy on Hostinger

[![Deploy on Hostinger](https://img.shields.io/badge/Deploy%20on-Hostinger-673DE6?style=for-the-badge&logo=hostinger&logoColor=white)](https://www.hostinger.com?REFERRALCODE=1AHEED16)

New Hostinger customers can get a discount through this link (up to 20% off eligible plans; the exact discount depends on the plan and can change).

1. Pick a plan with the button above. A web hosting plan is enough for a PHP project.
2. In hPanel open **Files > File Manager** and open the `public_html` folder.
3. On GitHub click **Code > Download ZIP**, unzip it and upload the files into `public_html`.
4. If the project needs a database, create one in hPanel (**Databases > MySQL Databases**) and put the details in the project config file (see Quick start).
5. Open your domain in the browser.

<sub>Affiliate disclosure: this is a referral link. If you buy through it, the maintainer may earn a commission at no extra cost to you. The project runs on any host.</sub>

## Contributing

Issues and pull requests are welcome. Please run `php tests/run-tests.php` before you open a pull request and keep the code plain PHP with no extra dependencies.

## License

MIT. See [LICENSE](LICENSE).
