<?php

declare(strict_types=1);

namespace Drupal\product_photo_studio\Service;

use Drupal\product_photo_studio\EnvKey;
use Drupal\user\UserDataInterface;

/**
 * Resolves provider credentials for the initiating user.
 *
 * Personal credentials are encrypted with AES-256-GCM. The encryption key is
 * a dedicated secret supplied by the host (environment variable or protected
 * file) and never lives in the database or exported configuration.
 */
final class ApiKeyResolver {

  private const CIPHER = 'aes-256-gcm';
  private const KEY_ENV_NAME = 'PRODUCT_PHOTO_STUDIO_ENCRYPTION_KEY';
  private const KEY_FILE = '../private/product_photo_studio.key';

  public function __construct(
    private readonly UserDataInterface $userData,
  ) {}

  /**
   * Returns the active credential mode.
   */
  public function mode(): string {
    return (string) (\Drupal::config('product_photo_studio.settings')->get('credential_mode') ?: 'site');
  }

  /**
   * Returns whether encrypted personal storage is usable on this host.
   */
  public function storageAvailable(): bool {
    if (!extension_loaded('openssl')) {
      return FALSE;
    }
    return $this->encryptionKey() !== NULL
      && in_array(self::CIPHER, openssl_get_cipher_methods(), TRUE);
  }

  /**
   * Returns whether the given user has the needed credential.
   */
  public function hasCredential(string $purpose, int $uid): bool {
    return $this->getCredential($purpose, $uid) !== NULL;
  }

  /**
   * Resolves the credential for a user and purpose, or NULL when missing.
   *
   * Mode is checked first: site mode always uses the environment key and
   * never a saved personal one.
   */
  public function getCredential(string $purpose, int $uid): ?string {
    if ($this->mode() === 'site') {
      $config = \Drupal::config('product_photo_studio.settings');
      $envName = (string) $config->get($purpose === 'image' ? 'image_key_env' : 'description_key_env');
      return $envName !== '' ? EnvKey::get($envName) : NULL;
    }
    $stored = $this->userData->get('product_photo_studio', $uid, $this->storedName($purpose));
    if (!is_string($stored) || $stored === '') {
      return NULL;
    }
    return $this->decrypt($stored);
  }

  /**
   * Saves an encrypted personal credential.
   */
  public function setCredential(string $purpose, int $uid, string $value): void {
    if (trim($value) === '') {
      throw new \InvalidArgumentException('A credential cannot be blank.');
    }
    if (!$this->storageAvailable()) {
      throw new \RuntimeException('Encrypted credential storage is unavailable. Ask the site owner to provision the encryption key and enable OpenSSL.');
    }
    $this->userData->set('product_photo_studio', $uid, $this->storedName($purpose), $this->encrypt($value));
  }

  /**
   * Removes a personal credential. Other users are never affected.
   */
  public function deleteCredential(string $purpose, int $uid): void {
    $this->userData->delete('product_photo_studio', $uid, $this->storedName($purpose));
  }

  /**
   * Returns a readable status for the UI.
   */
  public function status(string $purpose, int $uid): string {
    if (!$this->storageAvailable()) {
      return 'unavailable';
    }
    if ($this->mode() === 'site') {
      return $this->hasCredential($purpose, $uid) ? 'configured' : 'setup_needed';
    }
    return $this->hasCredential($purpose, $uid) ? 'configured' : 'setup_needed';
  }

  private function encrypt(string $value): string {
    $iv = random_bytes(12);
    $tag = '';
    $cipherText = openssl_encrypt($value, self::CIPHER, $this->encryptionKey(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipherText === FALSE) {
      throw new \RuntimeException('Could not encrypt the credential.');
    }
    return 'v1:' . base64_encode($iv . $tag . $cipherText);
  }

  private function decrypt(string $stored): ?string {
    if (!str_starts_with($stored, 'v1:')) {
      // Legacy/unreadable records resolve to NULL; the merchant re-enters the key.
      return NULL;
    }
    $raw = base64_decode(substr($stored, 3), TRUE);
    if ($raw === FALSE || strlen($raw) < 29) {
      return NULL;
    }
    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $cipherText = substr($raw, 28);
    $value = openssl_decrypt($cipherText, self::CIPHER, $this->encryptionKey(), OPENSSL_RAW_DATA, $iv, $tag);
    return $value === FALSE ? NULL : $value;
  }

  /**
   * Loads the dedicated encryption key from the environment or a protected
   * file. Never from database-backed state.
   */
  private function encryptionKey(): ?string {
    $value = EnvKey::get(self::KEY_ENV_NAME);
    if (is_string($value) && $value !== '') {
      return hash('sha256', $value, TRUE);
    }
    $path = \Drupal::root() . '/' . self::KEY_FILE;
    if (is_readable($path)) {
      $contents = trim((string) file_get_contents($path));
      if ($contents !== '') {
        return hash('sha256', $contents, TRUE);
      }
    }
    return NULL;
  }

  private function storedName(string $purpose): string {
    return 'credential_' . $purpose;
  }

}
