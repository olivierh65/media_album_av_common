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
 * and the per-album intent disagree, albums end up rendered empty
 * (frames/titles whose medias are all restricted) or wrongly hidden.
 * This service centralizes the *list-generation* rule for frontend
 * galleries, in order:
 *
 * 1. Bypass permission (`bypass albumav secure access`) → allowed.
 * 2. Album node access (standard Drupal API, incl. nodeaccess-module
 *    grants): a *published* album the user may not view excludes its
 *    medias — node rules are respected. Unpublished container albums
 *    are exempt: members commonly cannot view them directly (403 on
 *    the node page, no grants configured) while their published medias
 *    must still appear in the frontend gallery; requiring node view
 *    there hid every album (qual incident). Publication of the album
 *    is not itself a visibility condition for its medias.
 * 3. Per-album link restrictions on the album->media item
 *    (allowed_roles / allowed_users, and optionally the in-gallery
 *    flag) → when set and not matched by the user, denied. When
 *    visu_public is TRUE, the link grants public visibility in this
 *    album: roles/users restrictions and the media view check below
 *    are bypassed (album node access from step 2 is still enforced,
 *    and in_gallery = 0 still hides the media from the gallery).
 *    Anonymous public-selection rule: when the album has at least one
 *    visu_public = TRUE link, anonymous accounts only see the media
 *    linked with visu_public = TRUE. Other links stay hidden from the
 *    anonymous album listing/delivery even when the album node itself
 *    is viewable (which would otherwise let the album-view rescue rule
 *    below expose every media). The gallery flag still applies, and an
 *    authenticated account keeps the normal per-link rules.
 * 4. Media access (standard Drupal API): media viewable, or the
 *    (already checked) album viewable — the same rescue rule as file
 *    delivery, covering members who may see the album but lack a
 *    bundle-level media view grant.
 *
 * File *delivery* (media_album_s3 AlbumMediaAccess) remains the
 * authoritative backstop for direct file requests.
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

    // 1. Album node access first (standard API — nodeaccess grants
    // included). Only enforced for published albums: unpublished
    // containers are not directly viewable by members by design, and
    // gating on them hid entire galleries (qual incident).
    if ($album->isPublished() && !$album->access('view', $account)) {
      return FALSE;
    }

    // 2. Per-album link restrictions (if the media is linked from this
    // album through the dedicated field). No link item in this album =
    // no per-link restriction from this album.
    if ($album->hasField('field_media_album_av_media')) {
      $has_public_link = FALSE;
      $matched_link = NULL;
      foreach ($album->get('field_media_album_av_media') as $item) {
        $visu_public = FALSE;
        if (method_exists($item, 'isVisuPublic')) {
          $visu_public = $item->isVisuPublic();
        }
        elseif (isset($item->visu_public)) {
          $visu_public = (bool) $item->visu_public;
        }
        if ($visu_public) {
          $has_public_link = TRUE;
        }
        if ($matched_link !== NULL || (int) ($item->target_id ?? 0) !== (int) $media->id()) {
          continue;
        }
        $in_gallery = NULL;
        if (method_exists($item, 'isInAlbumGallery')) {
          $in_gallery = $item->isInAlbumGallery();
        }
        elseif (isset($item->in_album_gallery)) {
          $in_gallery = (bool) $item->in_album_gallery;
        }
        $matched_link = [
          'roles' => method_exists($item, 'getAllowedRoles') ? array_map('strval', (array) $item->getAllowedRoles()) : [],
          'users' => method_exists($item, 'getAllowedUsers') ? array_map('intval', (array) $item->getAllowedUsers()) : [],
          'in_gallery' => $in_gallery,
          'visu_public' => $visu_public,
        ];
      }

      if ($matched_link !== NULL) {
        $anonymous_public_only = $account->isAnonymous() && $has_public_link;
        if (!self::matchesLinkRestrictions(
          $matched_link['roles'],
          $matched_link['users'],
          $matched_link['in_gallery'],
          $account,
          $respect_gallery_flag,
          $matched_link['visu_public'],
          $anonymous_public_only
        )) {
          return FALSE;
        }
        if ($matched_link['visu_public']) {
          // Public media in this album: bypass media-level Drupal access
          // and role restrictions. Album node access was checked above.
          return TRUE;
        }
      }
      elseif ($account->isAnonymous() && $has_public_link) {
        // The album exposes a public selection and this media is not one
        // of its links: never expose it anonymously through this album.
        return FALSE;
      }
    }

    // 3. Media access (standard API), with the album-view rescue rule
    // used by file delivery: a member who may view the (published)
    // album sees its published medias even without a bundle-level
    // media view grant; for unpublished containers the media's own
    // view access decides (published + bundle grants).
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
   * @param bool $visu_public
   *   Whether the album->media link is marked publicly visible. TRUE
   *   bypasses role/user restrictions (gallery flag still applies).
   * @param bool $public_only
   *   TRUE for the anonymous public-selection mode (the album has at
   *   least one public link): only a link with visu_public TRUE passes.
   *
   * @return bool
   *   TRUE when the link restrictions let this account through.
   */
  public static function matchesLinkRestrictions(array $roles, array $users, ?bool $in_gallery, AccountInterface $account, bool $respect_gallery_flag = TRUE, bool $visu_public = FALSE, bool $public_only = FALSE): bool {
    if ($account->hasPermission('bypass albumav secure access')) {
      return TRUE;
    }
    if ($respect_gallery_flag && $in_gallery === FALSE) {
      return FALSE;
    }
    if ($public_only) {
      return $visu_public;
    }
    if ($visu_public) {
      return TRUE;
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
