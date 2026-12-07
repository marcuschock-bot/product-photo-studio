# Product Photo Studio

Turn plain phone photos into clean, studio-quality product images — directly inside your Drupal site.

Perfect for furniture shops: photograph a sofa in your showroom, upload it, and get a shop-ready studio image with a draft AI description. Everything stays unpublished until an admin reviews and approves it.

## How it works

1. **Upload** — snap product photos on any phone (multiple angles welcome)
2. **Generate** — the module sends each photo to an AI image-editing API that preserves the product's shape, colors, packaging, and branding while replacing the background and lighting
3. **Review** — drafts land in a private review queue where an admin can edit the title and description
4. **Publish** — approved photos appear in Drupal's Media Library, ready for product pages

## Requirements

- Drupal 11+ with **Drupal Commerce** installed and at least one store
- PHP 8.3+ with OpenSSL (AES-256-GCM) if you will use personal API keys
- An API key from [Pollinations](https://enter.pollinations.ai/keys) (free tier available) or any OpenAI-compatible image-edit provider
- The standard **Image** media type (the installer creates it if your site does not have it)

## Installation guide for site owners

Follow these steps in order on a compatible Drupal Commerce site. MYR is used
as the example currency; choose your own store's currency wherever it appears.

### 1. Put the module in place

Copy the `product_photo_studio` folder into your site's
`web/modules/custom/` directory (or upload the archive via
**Extend → Install new module**).

### 2. Enable the module

Go to **Extend** (`/admin/modules`) and enable **Product Photo Studio**.
Commerce Product is a soft dependency, so it does **not** enable
automatically. Before enabling Product Photo Studio, install Drupal Commerce
and enable **Commerce Product** yourself at **Extend** (`/admin/modules`).
Media and Media Library do enable automatically with this module.

The installer creates:

- The **Image** media type and its source field, if your site does not already have them
- The `studio_single` product type ("Studio Product (single SKU)") with the
  inline SKU and price widget on its Add Product form
- The `field_studio_images` field on **all** product types, including any
  existing ones, with its form and display components
- The `field_studio_generated` flag on image media, used by the review queue
- An empty Prompt Settings configuration (no categories are created)

### 3. Confirm your store currency

Your Commerce store's currency is used automatically. For a Malaysian store,
set it to **MYR** at **Commerce → Configuration → Store**. The module never
hardcodes a currency; each site uses its own.

### 4. Configure the image provider

Go to **Configuration → Media → Product Photo Studio**
(`/admin/config/media/product-photo-studio`).

- Set **Image API base URL** to your provider (e.g. `https://gen.pollinations.ai/v1` or `https://api.openai.com/v1`)
- Choose the **Image model** that matches that provider
- Set **Description provider base URL** and **Description model** for category recognition and review
- Keep **Credential mode** on **Site-managed keys** for the simplest setup

Then set the two key environment variables on your server. Names only are
stored in configuration; the values never enter the database or config export:

```yaml
# .ddev/config.local.yaml (DDEV)
web_environment:
  - POLLINATIONS_API_KEY=your_image_key
  - ILMU_API_KEY=your_description_key
```

```apache
# Shared hosting, .htaccess
SetEnv POLLINATIONS_API_KEY your_image_key
SetEnv ILMU_API_KEY your_description_key
```

Restart the web server after changing environment variables.

### 5. Create your first prompt category

Go to **Commerce → Configuration → Products → Prompt Settings**
(`/admin/commerce/config/product-studio/prompt-settings`) and click
**Add category**. For example:

- **Category name:** Sofas
- **How to recognize this category:** Upholstered seating with a backrest and arms.
- **Photography prompt:** Use a warm gray studio background. Preserve the sofa's upholstery color, seams, legs, and the camera angle of the reference photo.

Repeat for each product category your store sells. Categories are yours to
define; none are created for you.

### 6. Grant merchant permissions

Create a merchant role at **People → Roles** and grant it:

| Permission | Why |
|---|---|
| Use Product Photo Studio | Upload photos and generate |
| Create studio_single commerce_product | Add products |
| Update own studio_single commerce_product | Edit their products |
| View commerce_store | The product form needs the store |
| Manage own Product Studio API keys | Only if using personal keys |

Site administrators also need **Administer Product Photo Studio settings** to
configure providers, and **Manage Product Studio prompt settings** to manage
categories.

### 7. Try it as a merchant

Sign in with a merchant account and open
**Add Studio Product** at `/product/add/studio_single`. You should see the
title, inline SKU, your store's currency, and the **Product Studio Photo**
section together in the main form.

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
