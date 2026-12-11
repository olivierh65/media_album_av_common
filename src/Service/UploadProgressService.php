<?php

namespace Drupal\media_album_av_common\Service;

use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface;

/**
 * Per-file upload progress phases, shared by every upload entry point.
 *
 * The upload itself stays a plain synchronous request/response (Dropzone
 * chunked POSTs) — nothing about the transfer changes. Controllers
 * additionally record the current server-side phase (receiving, hashing,
 * storing, creating, attaching, thumbnail…) under a client-generated
 * token, and the browser polls it while the file is in flight to show
 * detailed status text in the Dropzone preview ("Calculating hash…"
 * before "To album…", for example).
 *
 * Storage is the expirable key-value store (one-hour TTL); entries are
 * write-once/read-many per token and simply expire after the upload.
 */
class UploadProgressService {

  /**
   * Key-value collection name.
   */
  const COLLECTION = 'media_album_av_common_upload_progress';

  /**
   * State time-to-live, in seconds.
   */
  const TTL = 3600;

  /**
   * The expirable key-value store.
   *
   * @var \Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface
   */
  protected $store;

  /**
   * Constructs an UploadProgressService.
   */
  public function __construct(KeyValueExpirableFactoryInterface $key_value_factory) {
    $this->store = $key_value_factory->get(self::COLLECTION);
  }

  /**
   * Whether a client token is well-formed enough to use as a store key.
   */
  public static function isValidToken(?string $token): bool {
    return $token !== NULL && preg_match('/^[A-Za-z0-9_-]{8,128}$/', $token) === 1;
  }

  /**
   * Records the current phase for an upload token.
   *
   * @param string|null $token
   *   Client-generated per-file token (upload_progress_token param).
   * @param string $phase
   *   Machine phase key (receiving, hashing, storing, creating,
   *   attaching, thumbnail, done, error…).
   * @param string|null $text
   *   Optional already-translated status text for display.
   */
  public function setPhase(?string $token, string $phase, ?string $text = NULL): void {
    if (!self::isValidToken($token)) {
      return;
    }
    $this->store->setWithExpire($token, [
      'phase' => $phase,
      'text' => $text,
      'updated' => time(),
    ], self::TTL);
  }

  /**
   * Reads the current state for an upload token.
   *
   * @return array{phase: string, text: string|null, updated: int}|null
   *   The stored state, or NULL when unknown/expired.
   */
  public function getState(?string $token): ?array {
    if (!self::isValidToken($token)) {
      return NULL;
    }
    $state = $this->store->get($token);
    return is_array($state) && isset($state['phase']) ? $state : NULL;
  }

}
