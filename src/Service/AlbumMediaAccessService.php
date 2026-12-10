<?php

namespace Drupal\media_album_av_common\Service;

use Drupal\Core\Session\AccountInterface;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;

/**
 * Single source of truth for "can this user see this media in this album".
 *
 * Media lists are generated in several places (frontend gallery style
 * plugins preloading, trait fallbacks, …). When the generation filter
 * and the file-delivery filter disagree, inaccessible albums end up
 * rendered with frames/titles whose covers and items answer 403. This
 * service centralizes the *list-generation* rule, mirroring file
 * delivery (media_album_s3 AlbumMediaAccess) for the media/album part:
 *
 * 1. Bypass permission (`bypass albumav secure access`) → allowed.
 * 2. Per-album link restrictions on the album->media item
 *    (allowed_roles / allowed_users, and optionally the in-gallery
 *    flag) → when set and not matched by the user, denied. (Delivery
 *    lets a direct media-view grant bypass link restrictions; list
 *    generation deliberately does not: per-album rights exist to
 *    restrict a media *in that album*.)
 * 3. Otherwise: allowed when the media itself is viewable by the user
 *    OR when the containing album node is viewable.
 *
 * The editor light table is intentionally NOT routed through this
 * service for its main listing: editors must see hidden/restricted
 * medias (badged), which is the opposite presentation rule.
 */
class AlbumMediaAccessService {

  /**
   * Whether the account may see the media in the given album context.
   *
   * @param \Drupal\media\MediaInterface $media
   *   The media entity.
   * @param \Drupal\node\NodeInterface $album
   *   The album node carrying the media link.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   Account to check (current user by default).
   * @param bool $respect_gallery_flag
   *   When TRUE (frontend lists), a link with in_album_gallery = 0
   *   excludes the media. Editors pass FALSE to list hidden medias.
   *
   * @return bool
   *   TRUE when the media belongs in a list generated for this account.
   */
  public function canViewMediaInAlbum(MediaInterface $media, NodeInterface $album, ?AccountInterface $account = NULL, bool $respect_gallery_flag = TRUE): bool {
    $account = $account ?? \Drupal::currentUser();
    if ($account->hasPermission('bypass albumav secure access')) {
      return TRUE;
    }

    // Per-album link restrictions (if the media is linked from this
    // album through the dedicated field). No link item in this album =
    // no per-link restriction from this album.
    if ($album->hasField('field_media_album_av_media')) {
      foreach ($album->get('field_media_album_av_media') as $item) {
        if ((int) ($item->target_id ?? 0) !== (int) $media->id()) {
          continue;
        }
        $roles = method_exists($item, 'getAllowedRoles') ? array_map('strval', (array) $item->getAllowedRoles()) : [];
        $users = method_exists($item, 'getAllowedUsers') ? array_map('intval', (array) $item->getAllowedUsers()) : [];
        $in_gallery = NULL;
        if (method_exists($item, 'isInAlbumGallery')) {
          $in_gallery = $item->isInAlbumGallery();
        }
        elseif (isset($item->in_album_gallery)) {
          $in_gallery = (bool) $item->in_album_gallery;
        }
        if (!self::matchesLinkRestrictions($roles, $users, $in_gallery, $account, $respect_gallery_flag)) {
          return FALSE;
        }
        break;
      }
    }

    return $media->access('view', $account) || $album->access('view', $account);
  }

  /**
   * Filters medias to those viewable by the account in this album.
   *
   * Keys are preserved so ID-keyed preload maps stay usable.
   *
   * @param \Drupal\media\MediaInterface[] $medias
   *   Media entities (any keys).
   * @param \Drupal\node\NodeInterface $album
   *   The album node.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   Account to check (current user by default).
   * @param bool $respect_gallery_flag
   *   See canViewMediaInAlbum().
   *
   * @return \Drupal\media\MediaInterface[]
   *   The viewable medias, original keys preserved.
   */
  public function filterMediasForAlbum(array $medias, NodeInterface $album, ?AccountInterface $account = NULL, bool $respect_gallery_flag = TRUE): array {
    $account = $account ?? \Drupal::currentUser();
    return array_filter(
      $medias,
      fn($media) => $media instanceof MediaInterface
        && $this->canViewMediaInAlbum($media, $album, $account, $respect_gallery_flag)
    );
  }

  /**
   * Pure link-restriction check (roles / users / gallery flag).
   *
   * @param string[] $roles
   *   Allowed role IDs on the link (empty = no role restriction).
   * @param int[] $users
   *   Allowed user IDs on the link (empty = no user restriction).
   * @param bool|null $in_gallery
   *   Gallery visibility on the link, NULL when the field has no such
   *   column (legacy references are treated as public).
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Account to check.
   * @param bool $respect_gallery_flag
   *   Whether in_gallery = FALSE excludes the media.
   *
   * @return bool
   *   TRUE when the link restrictions let this account through.
   */
  public static function matchesLinkRestrictions(array $roles, array $users, ?bool $in_gallery, AccountInterface $account, bool $respect_gallery_flag = TRUE): bool {
    if ($account->hasPermission('bypass albumav secure access')) {
      return TRUE;
    }
    if ($respect_gallery_flag && $in_gallery === FALSE) {
      return FALSE;
    }
    if ($roles === [] && $users === []) {
      return TRUE;
    }
    if ($users !== [] && in_array((int) $account->id(), array_map('intval', $users), TRUE)) {
      return TRUE;
    }
    if ($roles !== []) {
      $account_roles = $account->getRoles();
      foreach ($roles as $role) {
        if (in_array((string) $role, $account_roles, TRUE)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

}
