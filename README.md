# Product Photo Studio

A Drupal 11 module that turns ordinary phone photos into clean, studio-quality product images — built for small furniture businesses.

**The problem:** small furniture shops can't afford professional product photography. Photos taken on a phone in a dim showroom look bad next to polished e-commerce listings.

**The solution:** staff photograph a sofa on any phone, upload it, and Product Photo Studio generates a shop-ready studio image with a draft description. Everything stays unpublished until an admin reviews and approves it.

## How it works

1. **Upload** — snap product photos on any phone (multiple angles welcome)
2. **Generate** — each photo goes to an AI image-editing API that preserves the product's shape, colors, packaging, and branding while replacing only the background and lighting
3. **Review** — drafts land in a private review queue where an admin can edit the title and AI-written description
4. **Publish** — approved images appear in Drupal's Media Library, ready for product pages

## Features

- Phone-friendly multi-photo upload
- Four studio styles: Neutral, Dark premium, Lifestyle, Pure white
- AI-generated descriptions that use **only admin-entered measurements** (length, width, height, weight, material) — never invented numbers
- WordPress-style review workflow: nothing publishes without admin approval
- Granular permissions: shop staff generate, managers review, admins configure
- API keys read from environment variables — never stored in the database
- Works with any OpenAI-compatible image-edit provider (Pollinations by default)

## Requirements

- Drupal 11+
- PHP 8.3+
- An API key from [Pollinations](https://enter.pollinations.ai/keys) (free tier available)

## Installation

1. Copy the `web/modules/custom/product_photo_studio` folder into your site's `modules/custom/` directory (or upload the archive via **Extend → Install new module**).
2. Enable **Product Photo Studio** at `/admin/modules`.
3. Configure at `/admin/config/media/product-photo-studio`.

## API key setup

The module never stores API keys in the database. Set them as environment variables on your server:

```yaml
# .ddev/config.local.yaml (DDEV local development)
web_environment:
  - POLLINATIONS_API_KEY=your_key
```

```apache
# .htaccess (Apache shared hosting)
SetEnv POLLINATIONS_API_KEY your_key
```

## Permissions

| Permission | Who should have it |
|---|---|
| Use Product Photo Studio | Shop staff who upload photos |
| Review and publish studio photos | Store manager / admin |
| Administer Product Photo Studio settings | Site admin only |

## Recommended models

- **FLUX.2 Klein 4B** (`klein`) — free tier, good product fidelity
- **Nano Banana** (`nanobanana`) — highest quality, requires paid balance

## Project structure

```
web/modules/custom/product_photo_studio/
├── product_photo_studio.info.yml      # Module metadata
├── product_photo_studio.routing.yml   # Routes: /product-studio, settings, review queue
├── product_photo_studio.permissions.yml
├── product_photo_st.install            # Creates the studio_generated media flag
├── src/
│   ├── Controller/                     # Landing page
│   ├── Form/
│   │   ├── GenerateForm.php            # Upload + measurements + style picker
│   │   ├── ReviewForm.php              # Admin review queue
│   │   └── SettingsForm.php            # Provider configuration
│   ├── Service/
│   │   └── ImageProvider.php           # API calls + media creation
│   └── EnvKey.php                      # Cross-environment API key reading
├── css/studio.css
└── README.md
```

## Development

This project uses DDEV:

```bash
ddev start          # start the environment
ddev drush cr       # rebuild caches after code changes
ddev drush updb -y  # run database updates
ddev launch         # open the site in your browser
```

## License

MIT
