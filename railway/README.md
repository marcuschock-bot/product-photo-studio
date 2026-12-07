# Railway Demo Deployment

This directory deploys the Product Studio Photo demo on Railway. It is kept at
the project level so the module itself stays portable to any Drupal Commerce
site.

## Deployed commit

`108681f` (Railway deployment) on top of `6776c54` (clean-install fix).

## Railway services

1. **Web service** — this repository, built from `railway/Dockerfile`
2. **MySQL service** — Railway's private MySQL plugin
3. **Volume** — mounted at `/data`, stores uploads, generated images, private
   files, config sync, and the first-install marker

## Variables to set (values — never paste secrets into chat)

| Variable | Purpose |
|---|---|
| `MYSQL_HOST` | From the MySQL service reference |
| `MYSQL_PORT` | From the MySQL service reference (usually 3306) |
| `MYSQL_DATABASE` | Demo database name |
| `MYSQL_USER` | Demo database user |
| `MYSQL_PASSWORD` | **Demo-owned database password** |
| `MYSQL_ROOT_PASSWORD` | **Demo-owned root password** (MySQL plugin) |
| `DRUPAL_HASH_SALT` | Long random value; `openssl rand -base64 48` |
| `RAILWAY_PUBLIC_DOMAIN` | The actual Railway domain, e.g. `myapp.up.railway.app` |
| `RAILWAY_ENVIRONMENT` | Any non-empty value (activates settings.railway.php) |
| `PRODUCT_PHOTO_STUDIO_ENCRYPTION_KEY` | Only if using personal keys; skip for site-managed demo |
| `IMAGE_API_KEY` | **Demo-owned image generation key** |
| `ILMU_API_KEY` | **Demo-owned recognition/description key** |

Set the last two as the *names* in the module's provider settings
(`/admin/config/media/product-photo-studio`) — the values live only in Railway.

## First install (one time, inside the web service shell)

```bash
# 1. Install Drupal with the demo profile files.
DRUSH="vendor/bin/drush"
$DRUSH site:install standard \
  --db-url="mysql://$MYSQL_USER:$MYSQL_PASSWORD@$MYSQL_HOST:$MYSQL_PORT/$MYSQL_DATABASE" \
  --account-name=admin \
  --account-mail=admin@example.com \
  --site-name="Product Studio Photo Demo" \
  --no-interaction

# 2. Enable Commerce Product BEFORE Product Photo Studio.
$DRUSH en commerce_product --yes

# 3. Enable the module (its installer provisions everything else).
$DRUSH en product_photo_studio --yes
$DRUSH cr

# 4. Create the demo store with MYR.
$DRUSH php-eval "
  \$store = \Drupal\commerce_store\Entity\Store::create([
    'type' => 'online',
    'name' => 'Demo Store',
    'mail' => 'demo@example.com',
    'default_currency' => 'MYR',
    'address' => ['country_code' => 'MY', 'locality' => 'Kuala Lumpur'],
    'status' => TRUE,
  ]);
  \$store->save();
"

# 5. Create example prompt categories via the module's normal config entities.
$DRUSH php-eval "
  foreach ([['sofas', 'Sofas', 'Upholstered seating with a backrest and arms.', 'Use a warm gray studio background. Preserve the sofa upholstery color, seams, legs, and camera angle.'], ['footwear', 'Footwear', 'Shoes, boots, or sandals worn on the feet.', 'Use a pure white studio background. Preserve the footwear material, stitching, sole shape, and brand details.']] as \$p) {
    \Drupal\product_photo_studio\Entity\PromptProfile::create([
      'id' => \$p[0], 'label' => \$p[1],
      'recognitionDescription' => \$p[2], 'prompt' => \$p[3], 'enabled' => TRUE,
    ])->save();
  }
"

# 6. Create the merchant account with only the required permissions.
$DRUSH role-create merchant
$DRUSH role-add-perm merchant "access content"
$DRUSH role-add-perm merchant "view commerce_store"
$DRUSH role-add-perm merchant "use product photo studio"
$DRUSH role-add-perm merchant "create studio_single commerce_product"
$DRUSH role-add-perm merchant "update own studio_single commerce_product"
$DRUSH user-create dad
$DRUSH user-password dad --password="SET_PRIVATELY"
$DRUSH user-add-role dad merchant

# 7. Set the admin password privately (do not print it).
#    $DRUSH user-password admin --password="SET_PRIVATELY"

# 8. Mark the install complete so restarts do not reinstall.
mkdir -p /data
touch /data/installed.txt
```

## Persistence

The volume at `/data` holds `files/`, `private/`, and `config-sync/`.
The database lives in the Railway MySQL service. A redeploy restarts the web
container only; all store data, accounts, products, and images persist.

## URLs

- **Demo URL:** `https://<RAILWAY_PUBLIC_DOMAIN>`
- **Merchant login:** `https://<RAILWAY_PUBLIC_DOMAIN>/user/login`
- **Add Product:** `https://<RAILWAY_PUBLIC_DOMAIN>/product/add/studio_single`
