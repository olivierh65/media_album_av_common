<?php

declare(strict_types=1);

namespace Drupal\media_album_av_common\Service;

use Drupal\node\NodeInterface;

/**
 * Service UNIQUE chargé de SAUVER la hiérarchie définie.
 *
 * Hébergé dans media_album_av_common (toujours disponible) : une seule
 * façon de mettre à jour ces infos, pour la modale JS comme pour le
 * widget Drupal standard.
 *
 * Persiste la hiérarchie par album (champ JSON de groupement du noeud).
 * Le payload attendu est celui collecté par le JS :
 * ['levels' => ['node:xxx'|'media:yyy', ...] (ordre),
 *  'terms'  => [field_id => [tid, ...]] (ordre des termes par champ)].
 */
class TaxonomyHierarchySaver {

  public function __construct(
    protected TaxonomyHierarchyProvider $provider,
  ) {}

  /**
   * Sauve la hiérarchie d'un album.
   *
   * Les niveaux absents du payload sont supprimés ; les nouveaux champs
   * (venus du réservoir) sont ajoutés avec poids vides (ordre du payload
   * adopté). Les items non-groupement (caption_field, image_style, ...)
   * sont préservés.
   *
   * Seuls les termes utilisés dans l'album (+ Non classé) sont conservés :
   * les tids inconnus du payload sont ignorés pour ne pas polluer le JSON.
   *
   * @return array ['status' => 'ok', 'levels' => int, 'terms' => int]
   */
  public function saveAlbumHierarchy(NodeInterface $album, array $payload): array {
    $field_name = $this->provider->getGroupingFieldName();
    if (!$album->hasField($field_name)) {
      throw new \InvalidArgumentException(sprintf('Album has no field %s.', $field_name));
    }

    $current = $this->provider->getAlbumLevels($album);
    $current_by_field = [];
    foreach ($current as $entry) {
      $current_by_field[$entry['field']] = $entry;
      $bare = (string) preg_replace('/^(node|media):/', '', $entry['field']);
      $current_by_field[$bare] ??= $entry;
    }
    $ordered_levels = $payload['levels'] ?? [];
    $terms_by_field = $payload['terms'] ?? [];

    $reordered = [];
    if (is_array($ordered_levels) && !empty($ordered_levels)) {
      foreach ($ordered_levels as $level_ref) {
        if (is_int($level_ref)) {
          // Rétro-compat : ancien payload avec positions 1-based.
          $idx = $level_ref - 1;
          if (isset($current[$idx])) {
            $reordered[] = $current[$idx];
          }
          continue;
        }
        $prefixed = (string) $level_ref;
        if (!str_contains($prefixed, ':')) {
          $prefixed = $current_by_field[$prefixed]['field'] ?? $prefixed;
        }
        if (isset($current_by_field[$prefixed])) {
          $reordered[] = $current_by_field[$prefixed];
        }
        else {
          $reordered[] = ['field' => $prefixed, 'terms' => []];
        }
      }
    }
    else {
      $reordered = $current;
    }

    // Applique les ordres de termes (poids = position), limités aux termes
    // utilisés dans l'album (+ Non classé + termes déjà pondérés).
    $term_count = 0;
    foreach ($reordered as &$entry) {
      $prefixed = (string) $entry['field'];
      $field_id = (string) preg_replace('/^(node|media):/', '', $prefixed);
      // Clé préfixée (node:xxx / media:yyy) : évite la collision entre
      // champs homonymes de l'album et du média. Le fallback field_id
      // reste accepté pour les anciens payloads.
      $terms_key = $prefixed;
      $source = str_starts_with($prefixed, 'media:') ? 'media' : 'node';
      $allowed = [0 => TRUE];
      foreach ($this->provider->getUsedTermIds($album, $source, $field_id) as $tid) {
        $allowed[(int) $tid] = TRUE;
      }
      foreach (array_keys($entry['terms']) as $tid) {
        $allowed[(int) $tid] = TRUE;
      }
      $payload_terms = $terms_by_field[$terms_key] ?? $terms_by_field[$field_id] ?? NULL;
      if (is_array($payload_terms)) {
        $weights = [];
        foreach (array_values($payload_terms) as $tid) {
          $key = (string) (int) $tid;
          if (!isset($allowed[(int) $key])) {
            continue;
          }
          if (!isset($weights[$key])) {
            $weights[$key] = count($weights);
          }
        }
        // Préserve les poids des termes connus absents du payload
        // (nouveaux termes apparus depuis l'ouverture de la modale).
        foreach ($entry['terms'] as $tid => $weight) {
          if (!isset($weights[(string) $tid]) && isset($allowed[(int) $tid])) {
            $weights[(string) $tid] = count($weights);
          }
        }
        $entry['terms'] = $weights;
        $term_count += count($weights);
      }
      else {
        // Nettoie les poids obsolètes (termes plus utilisés).
        $cleaned = [];
        foreach ($entry['terms'] as $tid => $weight) {
          if (isset($allowed[(int) $tid])) {
            $cleaned[(string) $tid] = count($cleaned);
          }
        }
        $entry['terms'] = $cleaned;
        $term_count += count($cleaned);
      }
    }
    unset($entry);

    $new_values = [];
    foreach ($reordered as $entry) {
      $new_values[] = ['value' => json_encode($entry)];
    }
    foreach ($album->get($field_name) as $item) {
      $data = json_decode($item->value ?? '', TRUE);
      if (empty($data['field'])) {
        $new_values[] = ['value' => $item->value];
      }
    }
    $album->set($field_name, $new_values);
    $album->save();

    return [
      'status' => 'ok',
      'levels' => count($reordered),
      'terms' => $term_count,
    ];
  }

}
