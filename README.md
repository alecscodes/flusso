# 💳 Flusso

> **Personal finance** built with Laravel & Vue  
> Track accounts, transactions, recurring payments, and manage your money.
---

## 📋 Table of Contents

- [Quick Start](#-quick-start)
  - [Docker](#-docker)
  - [Hosting](#-hosting)
- [Features](#-features)
- [Configuration](#️-configuration)
  - [Registration Control](#-registration-control)
  - [IP Banning](#-ip-banning)
- [Artisan Commands](#-artisan-commands)
- [Tech Stack](#-tech-stack)
- [Development](#-development)
  - [Running Tests](#running-tests)
  - [Code Quality](#code-quality)
  - [Frontend Development](#frontend-development)
- [License](#-license)
- [Disclaimer](#️-disclaimer)
- [Support](#-support)

---

## 🚀 Quick Start

### 🐳 Docker

**Install**

```bash
git clone https://github.com/alecscodes/flusso.git && cd flusso
cp .env.example .env
sed -i "s|^APP_KEY=$|APP_KEY=base64:$(openssl rand -base64 32)|" .env
docker compose build
docker compose run --rm app php artisan migrate --force
docker compose up -d --wait
docker compose exec app php artisan optimize
```

The app runs on port 80. To use another port, set `APP_PORT` in `.env`. To cap memory per container, set `APP_MEMORY_LIMIT` (e.g. `1g`).

**Update**

```bash
git pull
docker compose build
docker compose run --rm app php artisan migrate --force
docker compose up -d --wait
docker compose exec app php artisan optimize
```

Your data (database and uploaded files) is kept in a Docker volume, so updates never delete it.

Update not showing up? Rebuild with `docker compose build --no-cache`.

### 🖥 Hosting

**Install**

1. Clone the project outside the public web folder (e.g. not inside `public_html` or `/var/www/html`) and set it up:

   ```bash
   git clone https://github.com/alecscodes/flusso.git ~/flusso && cd ~/flusso
   composer install --no-dev --optimize-autoloader
   cp .env.example .env && php artisan key:generate
   npm ci
   npm run build
   php artisan migrate --force
   php artisan optimize
   chmod -R 775 storage bootstrap/cache
   ```

2. Point your domain's document root to `~/flusso/public` (cPanel: Domains; nginx: `root`; Apache: `DocumentRoot`).
3. Add this cron job (`crontab -e`, or Cron Jobs in cPanel):

   ```
   * * * * * cd ~/flusso && php artisan schedule:run >> /dev/null 2>&1
   ```

**Update**

```bash
git pull
composer install --no-dev --optimize-autoloader
npm ci
npm run build
php artisan migrate --force
php artisan optimize
php artisan reload
```

Something broken after an update? Run `php artisan optimize:clear`, then `php artisan optimize`.

## ✨ Features

- 💰 **Multi-account management** – bank accounts, cards, and wallets in different currencies
- 📊 **Dashboard** – financial overview and summaries
- 📁 **Categories** – organize transactions by category
- 🔄 **Recurring payments** – track bills and subscriptions
- 📱 **Payments** – mark recurring payments as paid or unpaid
- 🔐 **Two-factor authentication** for enhanced security
- 🌙 **Dark mode** for comfortable use
- 📱 **Mobile-first responsive design**
- 🚫 **Bot blocking** – blocks crawlers and adds noindex headers
- 🛡️ **IP banning** – automatic ban on failed logins and suspicious paths

---

## ⚙️ Configuration

### 👥 Registration Control

- Registration is **automatically enabled** when no users exist (initial setup)
- Registration is **automatically disabled** after the first user is created
- Manual control available via **Settings → Registration**

### 🚫 IP Banning

Flusso automatically bans IPs for suspicious activity:

**Automatic bans triggered by:**

- 2 failed login attempts within an hour, without a successful login in between
- Accessing non-existent routes (e.g. `/wp-admin`) with a program; a wrong address opened in a browser bans nobody
- Finds the visitor's IP from the proxy headers (Cloudflare, `X-Forwarded-For`), which are only believed when the request comes from a private network, Cloudflare or an IP in `TRUSTED_PROXIES`
- Cloudflare's headers only count when Cloudflare itself sent the request. Not using it? Turn off **This site is behind Cloudflare** in **Settings → Banned IPs**
- With Cloudflare in front, let the server's firewall accept ports 80/443 only from Cloudflare

Bans expire after 90 days (`ip:unban --expired` runs daily).

**Unban commands:**

```bash
# Unban a specific IP
php artisan ip:unban 192.168.1.100

# Unban all IPs
php artisan ip:unban --all
```

You can also unban from **Settings → Banned IPs** in the dashboard.

### 🤖 Connect Claude

Flusso is an MCP server: Claude can read your balances and payments and book transactions for you.

1. Claude → **Settings → Connectors → Add custom connector**
2. URL: `https://your-domain/mcp`
3. Sign in to Flusso and press **Approve**.

Set `APP_URL` to the public https URL. The OAuth signing keys live in `storage/app/oauth`; create them once (and after every fresh volume) with:

```bash
mkdir -p storage/app/oauth && test -f storage/app/oauth/oauth-private.key || php artisan passport:keys --no-interaction
```

The connector's own addresses (`/mcp`, the OAuth ones and their discovery documents) are exempt from the bot blocker and never cause a ban. Access tokens last 30 days, refresh tokens a year; revoke access in **Settings → Connected Apps**.

### ✨ AI (optional)

**Settings → AI** takes any of these; everything keeps working without it.

- **A local model**, free and private: `docker compose --profile ai up -d`, then `docker compose exec ollama ollama pull qwen3:4b`. Provider `ollama`, model `qwen3:4b`, URL `http://ollama:11434`.
- **Your ChatGPT plan**: choose `ChatGPT plan` and **Continue with ChatGPT**. OpenAI decides which plans qualify (it announced Plus and Pro). It uses the same limits as ChatGPT; in [ChatGPT → Settings → Usage](https://chatgpt.com/settings/usage) you can cap Flusso's weekly share and refuse extra credits. The plan is personal, so only the person who connected it gets AI features.
- **Your Claude subscription**: choose `Claude subscription (Claude Code)` and follow the two commands shown there. You install the official Claude Code program in the storage volume and sign in yourself; Flusso only starts it, for the owner alone, and never sees the login. Anthropic [recommends API keys for apps](https://code.claude.com/docs/en/legal-and-compliance) and may change its rules, so use only your own subscription, for your own instance.
- **An API key** of OpenAI, Anthropic, Gemini, OpenRouter and others. Set a spending limit at the provider too.

Flusso stops after 1,000 AI requests a month unless you change the limit. Local models through Ollama have none.

---

## 🔧 Artisan Commands

| Command | Description |
|---------|-------------|
| `php artisan ip:unban <ip>` | Unban a specific IP address |
| `php artisan ip:unban --all` | Unban all banned IP addresses |
| `php artisan ip:unban --expired` | Unban IPs banned more than 90 days ago |

---

## 🛠 Tech Stack

| Category | Technology |
|----------|-----------|
| **Backend** | Laravel 13 · PHP 8.4+ |
| **Frontend** | Vue 3 · Inertia v3 · Tailwind CSS v4 |
| **Database** | SQLite (MySQL/PostgreSQL supported) |
| **Deployment** | Docker · Hosting |
| **Testing** | Pest PHP v4 |
| **Code Quality** | Laravel Pint · ESLint · Prettier |

---

## 🧪 Development

For local development:

```bash
git clone https://github.com/alecscodes/flusso.git
cd flusso
composer install && npm install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite && php artisan migrate
npm run build && composer run dev
```

Visit `http://localhost:8000` to access the application.

### Running Tests

```bash
php artisan test          # Run all tests
```

### Code Quality

```bash
vendor/bin/pint           # Format code with Laravel Pint
npm run lint              # Lint and fix JavaScript/TypeScript/Vue code (ESLint)
npm run format            # Format frontend code (Prettier)
npm run format:check      # Check frontend code formatting (Prettier)
```

### Frontend Development

```bash
npm run dev              # Start Vite dev server with hot reload
npm run build            # Build for production
```

---

## 📄 License

Anyone may use, change and share this project free of charge, at home or at work. **Nobody may sell it** or charge money for it, including paid hosting or support: [MIT License with the Commons Clause](LICENSE).

---

## ⚠️ Disclaimer

Flusso is provided **"as is"**, without warranty of any kind. You use it at your own risk, and the authors are not liable for any loss or damage, to the maximum extent permitted by law. It does not give financial advice: check every figure and keep your own records.

By installing or running it, you confirm that you have read and accept the [disclaimer](DISCLAIMER.md) and the license, and that you have checked the code yourself. If you do not agree, do not use it.

---

## 💬 Support

Need help? Found a bug? Have a feature request?

- 🐛 [Report an issue](https://github.com/alecscodes/flusso/issues)
- 💡 [Request a feature](https://github.com/alecscodes/flusso/issues/new)

---

<div align="center">

**Made with ❤️ for personal finance**

</div>
