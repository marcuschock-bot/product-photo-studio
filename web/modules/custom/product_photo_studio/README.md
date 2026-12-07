# Product Photo Studio

Turn plain phone photos into clean, studio-quality product images — directly inside your Drupal site.

Perfect for furniture shops: photograph a sofa in your showroom, upload it, and get a shop-ready studio image with a draft AI description. Everything stays unpublished until an admin reviews and approves it.

## How it works

1. **Upload** — snap product photos on any phone (multiple angles welcome)
2. **Generate** — the module sends each photo to an AI image-editing API that preserves the product's shape, colors, packaging, and branding while replacing the background and lighting
3. **Review** — drafts land in a private review queue where an admin can edit the title and description
4. **Publish** — approved photos appear in Drupal's Media Library, ready for product pages

## Requirements

- Drupal 11+
- PHP 8.3+
- An API key from [Pollinations](https://enter.pollinations.ai/keys) (free tier available) or any OpenAI-compatible image-edit provider

## Installation

1. Copy the `product_photo_studio` folder into your site's `web/modules/custom/` directory (or upload the archive via **Extend → Install new module**).
2. Enable **Product Photo Studio** at `/admin/modules`.
3. Configure at `/admin/config/media/product-photo-studio`.

## API key setup

The module never stores API keys in the database. Set them as environment variables on your server:

```yaml
# .ddev/config.local.yaml (DDEV)
web_environment:
  - POLLINATIONS_API_KEY=your_key
```

For shared hosting, add to your web server config or `.htaccess`:

```apache
SetEnv POLLINATIONS_API_KEY your_key
```

## Permissions

| Permission | Who should have it |
|---|---|
| Use Product Photo Studio | Shop staff who upload photos |
| Review and publish studio photos | Store manager / admin |
| Administer Product Photo Studio settings | Site admin only |

## Recommended models

- **FLUX.2 Klein 4B** (`klein`) — free tier, fast, good product fidelity
- **Nano Banana** (`nanobanana`) — highest quality, requires paid balance

## Workflow tips

- Fill in measurements (length/width/height/weight/material) before generating so the AI description uses real numbers, not invented ones.
- Generate one photo at a time for best reference fidelity; multiple uploads create one studio image each.


## Personal API key encryption (site owner setup)

When Credential mode is set to **Personal**, each merchant's API keys are
encrypted with AES-256-GCM before being stored in the `users_data` table.

The encryption key must be provisioned by the site owner and must **not** live
in the database or exported configuration. Provide it in one of two ways:

**Environment variable (recommended, e.g. DDEV):**

```yaml
# .ddev/config.local.yaml
web_environment:
  - PRODUCT_PHOTO_STUDIO_ENCRYPTION_KEY=<long random secret>
```

**Protected file:**

Create `<project>/private/product_photo_studio.key` containing one long
random secret, readable by the web server, excluded from Git and config
export. Keep the directory outside the web root.

Generate a suitable secret:

```bash
openssl rand -base64 48
```

**Backup:** store this key securely alongside (not inside) database backups.
If it is lost, saved personal keys cannot be decrypted; merchants must enter
them again. If it changes, existing records become unreadable and users are
prompted to re-enter their keys; no secret is ever exposed.

Requirements: PHP OpenSSL with the `aes-256-gcm` cipher (standard in DDEV and
typical hosting). If either the cipher or the key is missing, the My API
settings page refuses to accept credentials and explains the fix.
