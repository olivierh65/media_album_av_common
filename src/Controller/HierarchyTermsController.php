<?php

namespace Drupal\media_album_av_common\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\media_album_av_common\Service\TaxonomyHierarchyProvider;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Expose les termes d'un champ de groupement pour un album (AJAX).
 *
 * Même calcul que le widget Drupal standard (GroupingFieldsWidget) :
 * TaxonomyHierarchyProvider::getTerms() limité aux termes utilisés dans
 * l'album (+ "Non classé"), ordonnés poids album > ordre global >
 * alphabétique. La modale JS appelle cette route quand une taxonomie est
 * déposée dans la zone "tri", au lieu d'embarquer tous les termes.
 */
class HierarchyTermsController extends ControllerBase {

  public function __construct(
    protected TaxonomyHierarchyProvider $provider,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('media_album_av_common.taxonomy_hierarchy_provider')
    );
  }

  /**
   * Retourne les termes ordonnés d'un champ pour un album.
   *
   * @param \Drupal\node\NodeInterface $node
   *   L'album.
   * @param string $prefixed_field
   *   Champ préfixé (node:xxx ou media:yyy).
   */
  public function getTerms(NodeInterface $node, string $prefixed_field, Request $request): JsonResponse {
    if ($node->bundle() !== 'media_album_av') {
      return new JsonResponse(['status' => 'error', 'message' => 'Not an album.'], 404);
    }
    if (!$node->access('update')) {
      return new JsonResponse(['status' => 'error', 'message' => 'Access denied.'], 403);
    }

    $parts = explode(':', $prefixed_field, 2);
    if (count($parts) !== 2) {
      return new JsonResponse(['status' => 'error', 'message' => 'Invalid field.'], 400);
    }
    [$source, $field_id] = $parts;
    if (!in_array($source, ['node', 'media'], TRUE)) {
      return new JsonResponse(['status' => 'error', 'message' => 'Invalid source.'], 400);
    }

    // Retrouve la définition du champ (tous champs, pas seulement taxos).
    $known = NULL;
    foreach ($this->provider->getAllTaxonomies() as $taxo) {
      if ($taxo['prefixed_field'] === $prefixed_field || $taxo['field_id'] === $field_id) {
        $known = $taxo;
        break;
      }
    }
    if (!$known) {
      return new JsonResponse(['status' => 'error', 'message' => 'Unknown field.'], 404);
    }
    if (empty($known['is_taxonomy'])) {
      return new JsonResponse([
        'status' => 'ok',
        'field' => $prefixed_field,
        'is_taxonomy' => FALSE,
        'terms' => [],
      ]);
    }

    // Poids album éventuels (ordre déjà enregistré dans le JSON).
    $album_weights = [];
    foreach ($this->provider->getAlbumLevels($node) as $level) {
      $level_field = (string) ($level['field'] ?? '');
      if ($level_field === $prefixed_field
        || preg_replace('/^(node|media):/', '', $level_field) === $field_id) {
        $album_weights = $level['terms'] ?? [];
        break;
      }
    }

    $terms = $this->provider->getTerms(
      $field_id,
      $known['vocabularies'] ?? [],
      $album_weights,
      $this->provider->getUsedTermIds($node, $source, $field_id)
    );

    return new JsonResponse([
      'status' => 'ok',
      'field' => $prefixed_field,
      'is_taxonomy' => TRUE,
      'terms' => $terms,
    ]);
  }

}
