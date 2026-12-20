<?php

declare(strict_types=1);

namespace Drupal\media_album_av_common\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;

/**
 * Source UNIQUE de lecture : taxonomies + termes + ordre éventuel.
 *
 * Hébergé dans media_album_av_common (toujours disponible) pour qu'il n'y
 * ait qu'une seule façon d'accéder à ces infos :
 * - la modale JS (grouping_hierarchy_ui),
 * - le widget Drupal standard (GroupingFieldsWidget),
 * - le tableau de bord.
 *
 * Règle de périmètre : on se limite aux TERMES UTILISÉS DANS L'ALBUM
 * (+ le pseudo-terme "Non classé", tid 0). Les vocabulaires complets ne
 * sont jamais exposés : seuls les tids portés par les médias de l'album
 * (ou déjà pondérés dans le JSON de groupement) sont retournés.
 * Exception : les entrées globales [G] (getGlobalTaxonomies) exposent tous
 * les termes d'un vocabulaire ; elles servent uniquement à la configuration
 * multi-albums (settings media_album_av), jamais à l'édition d'un album.
 *
 * Le provider transmet l'ensemble des informations structurées
 * (toutes les taxos concernées avec leurs termes utilisés) ; c'est le JS
 * qui décide de l'affichage :
 * - réservoir : nom de la taxonomie seule (termes masqués),
 * - tri ("niveaux") : taxonomie + termes.
 */
class TaxonomyHierarchyProvider {

  /**
   * Cache par requête de getAllTaxonomies().
   */
  protected ?array $allTaxonomiesCache = NULL;

  /**
   * Cache par requête de getGlobalTaxonomies().
   */
  protected ?array $globalTaxonomiesCache = NULL;

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected AlbumGroupingFieldsService $groupingFieldsService,
  ) {}

  /**
   * Nom du champ JSON de groupement sur le noeud album.
   */
  public function getGroupingFieldName(): string {
    return (string) ($this->configFactory->get('media_album_av.settings')->get('grouping_config_field') ?? 'field_media_album_av_grouping');
  }

  /**
   * Tous les champs utilisables comme niveaux (node + media).
   *
   * Référence = le widget content/edit (AlbumGroupingFieldsService) : TOUS
   * les champs (textes, dates, entity_reference, ...), pas seulement les
   * taxonomies. C'est cette liste qui est correcte.
   *
   * Chaque entrée porte :
   * - 'is_taxonomy' : TRUE si entity_reference -> taxonomy_term ;
   * - 'vocabularies' : vocabulaires cibles (vide sinon) ;
   * - 'terms' : rempli par buildAlbumPayload() pour les taxos uniquement
   *   (termes utilisés dans l'album + Non classé), [] sinon.
   *
   * @return array
   *   Liste de ['field_id', 'prefixed_field', 'label', 'source', 'type',
   *   'is_taxonomy', 'vocabularies'] triée alphabétiquement.
   */
  public function getAllTaxonomies(): array {
    if ($this->allTaxonomiesCache !== NULL) {
      return $this->allTaxonomiesCache;
    }
    $pool = [];
    $seen = [];
    $node_fields = $this->groupingFieldsService->getNodeFields();
    $media_fields = $this->groupingFieldsService->getMediaFields();
    foreach (['node' => $node_fields, 'media' => $media_fields] as $source => $fields) {
      foreach ($fields as $field_name => $cfg) {
        if (isset($seen[$source . ':' . $field_name])) {
          continue;
        }
        $seen[$source . ':' . $field_name] = TRUE;
        $is_taxonomy = ($cfg['type'] ?? '') === 'entity_reference';
        $vids = [];
        if ($is_taxonomy) {
          $def = $this->loadFieldDefinition($source, $field_name);
          if (!$def || $def->getSetting('target_type') !== 'taxonomy_term') {
            $is_taxonomy = FALSE;
          }
          else {
            $vids = array_values((array) ($def->getSetting('handler_settings')['target_bundles'] ?? []));
          }
        }
        $pool[] = [
          'field_id' => $field_name,
          'prefixed_field' => $source . ':' . $field_name,
          // "[A] " (album/node) or "[M] " (media) prefix, so mixed selects
          // (grouping levels) tell the source of each field at a glance.
          'label' => ($source === 'media' ? '[M] ' : '[A] ') . ($cfg['label'] ?? $field_name),
          'source' => $source,
          'type' => $cfg['type'] ?? '',
          'is_taxonomy' => $is_taxonomy,
          'vocabularies' => $vids,
        ];
      }
    }
    // Grouped by source (album fields first, then media fields), then
    // alphabetical by label within each group.
    usort($pool, function ($a, $b) {
      $source_order = ['node' => 0, 'media' => 1];
      $cmp = ($source_order[$a['source']] ?? 2) <=> ($source_order[$b['source']] ?? 2);
      return $cmp !== 0 ? $cmp : strcasecmp($a['label'], $b['label']);
    });
    return $this->allTaxonomiesCache = $pool;
  }

  /**
   * Alias : la "liste des taxonomies" = tous les champs groupables.
   *
   * Conservé pour compatibilité (modale JS, dashboard). Les champs non-taxo
   * portent 'is_taxonomy' => FALSE et 'terms' => [].
   */
  public function getAllFields(): array {
    return $this->getAllTaxonomies();
  }

  /**
   * Champs de groupement, éventuellement complétés des taxonomies [G].
   *
   * Source unique pour les selects : les taxonomies globales sont placées
   * en tête quand elles sont demandées, puis les champs album/média.
   *
   * @param bool $include_globals
   *   Inclure les entrées globales [G] (une par vocabulaire).
   *
   * @return array
   *   Même structure que getAllTaxonomies(), plus les entrées globales.
   */
  public function getGroupingTaxonomies(bool $include_globals = FALSE): array {
    $taxonomies = $this->getAllTaxonomies();
    if ($include_globals) {
      return array_merge($this->getGlobalTaxonomies(), $taxonomies);
    }
    return $taxonomies;
  }

  /**
   * Options de select [prefixed_field => label] pour les champs de groupement.
   *
   * @param bool $include_globals
   *   Inclure les taxonomies globales [G].
   * @param bool $taxonomies_only
   *   Ne garder que les champs de type taxonomie.
   *
   * @return array<string, string>
   *   Options triées dans l'ordre de getGroupingTaxonomies().
   */
  public function getGroupingFieldOptions(bool $include_globals = FALSE, bool $taxonomies_only = FALSE): array {
    $options = [];
    foreach ($this->getGroupingTaxonomies($include_globals) as $taxo) {
      if ($taxonomies_only && empty($taxo['is_taxonomy'])) {
        continue;
      }
      $options[$taxo['prefixed_field']] = $taxo['label'];
    }
    return $options;
  }

  /**
   * Taxonomies globales : une entrée [G] par vocabulaire cible des champs
   * de taxonomie (node + media).
   *
   * Contrairement aux champs de getAllTaxonomies(), une entrée globale
   * expose TOUS les termes de son vocabulaire (pas seulement ceux utilisés
   * dans un album). Elle sert à ordonner les termes d'une taxonomie pour
   * que le tri/regroupement de tous les albums (fancybox) s'appuie sur un
   * ordre complet et commun.
   *
   * @return array
   *   Liste de ['field_id', 'prefixed_field', 'label', 'source', 'type',
   *   'is_taxonomy', 'is_global', 'vocabularies'].
   */
  public function getGlobalTaxonomies(): array {
    if ($this->globalTaxonomiesCache !== NULL) {
      return $this->globalTaxonomiesCache;
    }
    $vids = [];
    foreach ($this->getAllTaxonomies() as $taxo) {
      if (empty($taxo['is_taxonomy'])) {
        continue;
      }
      foreach ((array) ($taxo['vocabularies'] ?? []) as $vid) {
        $vid = (string) $vid;
        if ($vid !== '') {
          $vids[$vid] = TRUE;
        }
      }
    }
    if (empty($vids)) {
      return $this->globalTaxonomiesCache = [];
    }

    $labels = [];
    try {
      $vocabularies = $this->entityTypeManager
        ->getStorage('taxonomy_vocabulary')
        ->loadMultiple(array_keys($vids));
      foreach ($vocabularies as $vid => $vocabulary) {
        $labels[(string) $vid] = $this->globalTaxonomyLabel((string) $vocabulary->label(), (string) $vid);
      }
    }
    catch (\Throwable) {
      // Fallback : libellé déduit du champ ou du vid.
    }

    $globals = [];
    foreach (array_keys($vids) as $vid) {
      $vid = (string) $vid;
      $globals[] = [
        'field_id' => 'global:' . $vid,
        'prefixed_field' => 'global:' . $vid,
        'label' => '[G] ' . ($labels[$vid] ?? $this->globalTaxonomyLabel('', $vid)),
        'source' => 'global',
        'type' => 'entity_reference',
        'is_taxonomy' => TRUE,
        'is_global' => TRUE,
        'vocabularies' => [$vid],
      ];
    }
    usort($globals, fn($a, $b) => strcasecmp($a['label'], $b['label']));
    return $this->globalTaxonomiesCache = $globals;
  }

  /**
   * Libellé court d'une taxonomie globale.
   *
   * Retire le préfixe historique "Media Album AV " des noms de vocabulaires
   * (ex. "Media Album AV Event" -> "Event") et retombe sur le libellé du
   * premier champ taxo du vocabulaire si le nom du vocabulaire est vide.
   */
  protected function globalTaxonomyLabel(string $vocabulary_label, string $vid): string {
    $label = trim((string) preg_replace('/^Media Album AV\s+/i', '', trim($vocabulary_label)));
    if ($label !== '') {
      return $label;
    }
    foreach ($this->getAllTaxonomies() as $taxo) {
      if (!empty($taxo['is_taxonomy'])
        && in_array($vid, (array) ($taxo['vocabularies'] ?? []), TRUE)) {
        $field_label = trim((string) preg_replace('/^\[[AM]\]\s*/', '', (string) $taxo['label']));
        if ($field_label !== '') {
          return $field_label;
        }
      }
    }
    return $vid;
  }

  /**
   * Tous les tids (hors pseudo-terme 0) d'un vocabulaire.
   *
   * @return int[]
   */
  public function getAllTermIds(string $vid): array {
    return array_map('intval', array_keys($this->loadTermLabels([$vid])));
  }

  /**
   * Termes ordonnés d'une taxonomie, LIMITÉS À CEUX UTILISÉS DANS L'ALBUM.
   *
   * Ordre de priorité (cohérent widget Drupal <-> modale JS) :
   * 1. poids album ($album_weights, tid => weight),
   * 2. ordre global (State API, via $global_order),
   * 3. alphabétique.
   * Inclut toujours le pseudo-terme "Non classé" (tid 0).
   *
   * @param string $field_id
   *   Nom de champ nu (sans préfixe).
   * @param string[] $vids
   *   Vocabulaires concernés.
   * @param array $album_weights
   *   Poids album éventuels [tid => weight].
   * @param int[]|null $used_tids
   *   Tids utilisés dans l'album pour ce champ. NULL = pas de filtre
   *   (tous les termes du vocabulaire) ; [] = aucun terme utilisé
   *   (seul "Non classé" est retourné).
   * @param int[] $global_order
   *   Ordre global des tids (State API, modale globale).
   *
   * @return array
   *   Liste de ['id', 'label', 'vid', 'weight'].
   */
  public function getTerms(string $field_id, array $vids, array $album_weights = [], ?array $used_tids = NULL, array $global_order = []): array {
    $all = $this->loadTermLabels($vids);
    // Pseudo-terme "Non classé" (tid 0), comme dans GroupingFieldsWidget.
    $all[0] = 'Non classé';

    // Limite aux termes utilisés dans l'album (+ Non classé + termes déjà
    // pondérés dans le JSON, pour ne jamais perdre un ordre enregistré).
    if (is_array($used_tids)) {
      $allowed = [];
      foreach ($used_tids as $tid) {
        $allowed[(int) $tid] = TRUE;
      }
      $allowed[0] = TRUE;
      foreach (array_keys($album_weights) as $tid) {
        $allowed[(int) $tid] = TRUE;
      }
      foreach (array_keys($all) as $tid) {
        if (!isset($allowed[(int) $tid])) {
          unset($all[$tid]);
        }
      }
    }

    $weighted = [];
    foreach ($all as $tid => $label) {
      $key = (string) $tid;
      if (isset($album_weights[$key])) {
        $weighted[$tid] = ['label' => $label, 'weight' => (int) $album_weights[$key]];
      }
    }
    uasort($weighted, fn($a, $b) => $a['weight'] <=> $b['weight'] ?: strcasecmp($a['label'], $b['label']));

    $global_rank = array_flip(array_map('intval', $global_order));
    $rest = [];
    foreach ($all as $tid => $label) {
      if (!isset($weighted[$tid])) {
        $rest[$tid] = $label;
      }
    }
    uksort($rest, function ($a, $b) use ($global_rank, $rest) {
      $ra = $global_rank[(int) $a] ?? PHP_INT_MAX;
      $rb = $global_rank[(int) $b] ?? PHP_INT_MAX;
      return $ra <=> $rb ?: strcasecmp((string) $rest[$a], (string) $rest[$b]);
    });

    $ordered = [];
    foreach ($weighted as $tid => $entry) {
      $ordered[] = [
        'id' => (int) $tid,
        'label' => (string) $entry['label'],
        'vid' => $this->vidOf((int) $tid, $vids),
        'weight' => count($ordered),
      ];
    }
    foreach ($rest as $tid => $label) {
      $ordered[] = [
        'id' => (int) $tid,
        'label' => (string) $label,
        'vid' => $this->vidOf((int) $tid, $vids),
        'weight' => count($ordered),
      ];
    }
    return $ordered;
  }

  /**
   * Tids utilisés dans l'album pour un champ taxo (node ou media).
   *
   * - source "node" : valeurs du champ sur le noeud album ;
   * - source "media" : union des valeurs du champ sur les médias liés.
   * Le pseudo-terme 0 ("Non classé") n'est jamais inclus ici (ajouté
   * systématiquement par getTerms()).
   *
   * @return int[]
   */
  public function getUsedTermIds(NodeInterface $album, string $source, string $field_id): array {
    $used = [];
    if ($source === 'node') {
      if ($album->hasField($field_id)) {
        foreach ($album->get($field_id)->getValue() as $item) {
          if (!empty($item['target_id'])) {
            $used[(int) $item['target_id']] = TRUE;
          }
        }
      }
      return array_keys($used);
    }
    foreach ($this->getAlbumMediaIds($album) as $mid) {
      try {
        $media = $this->entityTypeManager->getStorage('media')->load($mid);
      }
      catch (\Throwable) {
        continue;
      }
      if (!$media || !$media->hasField($field_id)) {
        continue;
      }
      foreach ($media->get($field_id)->getValue() as $item) {
        if (!empty($item['target_id'])) {
          $used[(int) $item['target_id']] = TRUE;
        }
      }
    }
    return array_keys($used);
  }

  /**
   * IDs des médias liés à l'album (champs entity_reference -> media).
   *
   * @return int[]
   */
  public function getAlbumMediaIds(NodeInterface $album): array {
    $ids = [];
    try {
      foreach ($album->getFields() as $field) {
        $def = $field->getFieldDefinition();
        if (!in_array($def->getType(), ['entity_reference', 'media_album_media_reference'], TRUE)) {
          continue;
        }
        if ($def->getSetting('target_type') !== 'media') {
          continue;
        }
        foreach ($field->getValue() as $item) {
          if (!empty($item['target_id'])) {
            $ids[(int) $item['target_id']] = TRUE;
          }
        }
      }
    }
    catch (\Throwable) {
    }
    return array_keys($ids);
  }

  /**
   * Payload complet pour un album : niveaux + réservoir, avec termes.
   *
   * TOUS les champs (taxos ou non, comme le widget). Termes limités à ceux
   * utilisés dans l'album (+ Non classé) pour les champs taxo ; [] sinon.
   * Le JS affiche : niveaux = champ + termes (si taxo), réservoir = nom seul
   * (termes présents dans les données mais masqués).
   *
   * @return array
   *   ['max_levels', 'levels' => [... avec terms], 'pool' => [... avec terms],
   *   'taxonomies' => [... avec terms], 'album_id' => int]
   */
  public function buildAlbumPayload(NodeInterface $album, array $global_levels = [], int $max_levels = 5, array $global_term_orders = []): array {
    $album_levels = $this->getAlbumLevels($album);

    $global_by_field = [];
    foreach ($global_levels as $level => $cfg) {
      if (!empty($cfg['field_id'])) {
        $global_by_field[$cfg['field_id']] = $cfg + ['level' => $level];
      }
    }

    if (empty($album_levels)) {
      foreach ($global_levels as $level => $cfg) {
        if (!empty($cfg['field_id'])) {
          $album_levels[] = ['field' => $this->toPrefixedField($cfg['field_id']), 'terms' => []];
        }
      }
    }

    // Index des champs connus (tous, pas seulement les taxos).
    $fields_by_key = [];
    foreach ($this->getAllTaxonomies() as $taxo) {
      $fields_by_key[$taxo['prefixed_field']] = $taxo;
      $fields_by_key[$taxo['field_id']] ??= $taxo;
    }

    $levels = [];
    $position = 1;
    // Clé = champ PRÉFIXÉ (node:xxx / media:xxx) et non le field_id nu :
    // deux champs homonymes album + média doivent rester distinguables
    // (sinon l'un disparaît du réservoir dès que l'autre est utilisé comme
    // niveau).
    $used_fields = [];
    foreach ($album_levels as $entry) {
      $prefixed = (string) $entry['field'];
      // Les anciens niveaux globaux [G] ne sont plus édités dans la
      // hiérarchie d'un album (le multi-albums se configure dans les
      // settings de media_album_av).
      if (str_starts_with($prefixed, 'global:')) {
        continue;
      }

      $field_id = (string) preg_replace('/^(node|media):/', '', $prefixed);
      $source = str_starts_with($prefixed, 'media:') ? 'media' : 'node';
      $known = $fields_by_key[$prefixed] ?? $fields_by_key[$field_id] ?? NULL;
      $is_taxonomy = $known['is_taxonomy'] ?? TRUE;
      $global = $global_by_field[$field_id] ?? NULL;
      $vids = $known['vocabularies'] ?? [];
      if ($known && !empty($known['vocabularies'])) {
        $vids = $known['vocabularies'];
      }
      elseif ($global && !empty($global['vocabularies'])) {
        $vids = $global['vocabularies'];
      }
      $terms = $is_taxonomy
        ? $this->getTerms($field_id, $vids, $entry['terms'] ?? [], $this->getUsedTermIds($album, $source, $field_id), $global_term_orders[$field_id] ?? [])
        : [];

      $levels[] = [
        'level' => $position,
        'field_id' => $field_id,
        'prefixed_field' => $prefixed,
        'vocabularies' => $vids,
        'label' => $this->buildLevelLabel($source, $field_id),
        'is_taxonomy' => $is_taxonomy,
        'terms' => $terms,
      ];
      $used_fields[$prefixed] = TRUE;
      $position++;
    }

    // Réservoir : tous les champs non utilisés, AVEC leurs termes utilisés
    // (champs taxo uniquement, [] sinon).
    $pool = [];
    foreach ($this->getAllTaxonomies() as $taxo) {
      if (isset($used_fields[$taxo['prefixed_field']])) {
        continue;
      }
      $taxo['terms'] = $taxo['is_taxonomy'] ? $this->getTerms(
        $taxo['field_id'],
        $taxo['vocabularies'],
        [],
        $this->getUsedTermIds($album, $taxo['source'], $taxo['field_id']),
        $global_term_orders[$taxo['field_id']] ?? []
      ) : [];
      $pool[] = $taxo;
    }

    // Vue "tous champs" (référentiel complet pour le JS).
    $taxonomies = [];
    foreach ($this->getAllTaxonomies() as $taxo) {
      $taxo['terms'] = $taxo['is_taxonomy'] ? $this->getTerms(
        $taxo['field_id'],
        $taxo['vocabularies'],
        [],
        $this->getUsedTermIds($album, $taxo['source'], $taxo['field_id']),
        $global_term_orders[$taxo['field_id']] ?? []
      ) : [];
      $taxo['in_levels'] = isset($used_fields[$taxo['prefixed_field']]);
      $taxonomies[] = $taxo;
    }

    return [
      'max_levels' => $max_levels,
      'levels' => $levels,
      'pool' => $pool,
      'taxonomies' => $taxonomies,
      'album_id' => (int) $album->id(),
    ];
  }

  /**
   * Niveaux de groupement stockés sur l'album (JSON field).
   *
   * @return array
   *   Liste de ['field' => 'node:xxx'|'media:yyy'|'global:vid',
   *   'terms' => [tid => weight]].
   */
  public function getAlbumLevels(NodeInterface $album): array {
    $field_name = $this->getGroupingFieldName();
    if (!$album->hasField($field_name)) {
      return [];
    }
    $levels = [];
    foreach ($album->get($field_name) as $item) {
      $data = json_decode($item->value ?? '', TRUE);
      if (!empty($data['field'])) {
        $levels[] = [
          'field' => (string) $data['field'],
          'terms' => is_array($data['terms'] ?? NULL) ? $data['terms'] : [],
        ];
      }
    }
    return $levels;
  }

  /**
   * Charge les libellés des termes des vocabulaires donnés.
   *
   * @return array [tid => label]
   */
  protected function loadTermLabels(array $vids): array {
    $all = [];
    foreach ($vids as $vid) {
      try {
        $ids = $this->entityTypeManager->getStorage('taxonomy_term')->getQuery()
          ->accessCheck(FALSE)
          ->condition('vid', $vid)
          ->sort('weight')
          ->sort('name')
          ->execute();
        if (empty($ids)) {
          continue;
        }
        foreach ($this->entityTypeManager->getStorage('taxonomy_term')->loadMultiple($ids) as $tid => $term) {
          $all[(int) $tid] = (string) $term->label();
        }
      }
      catch (\Throwable) {
        continue;
      }
    }
    return $all;
  }

  /**
   * Vocabulaire d'un terme (badge dans la modale).
   */
  protected function vidOf(int $tid, array $vids): string {
    if ($tid === 0) {
      return '';
    }
    try {
      $term = $this->entityTypeManager->getStorage('taxonomy_term')->load($tid);
      if ($term) {
        return (string) $term->bundle();
      }
    }
    catch (\Throwable) {
    }
    return (string) reset($vids);
  }

  /**
   * Définition de champ pour une taxonomie node/media.
   */
  protected function loadFieldDefinition(string $source, string $field_name): ?\Drupal\Core\Field\FieldDefinitionInterface {
    $bundles = $source === 'media'
      ? $this->getAcceptedMediaBundles()
      : ['media_album_av'];
    foreach ($bundles as $bundle) {
      try {
        $defs = $this->entityFieldManager->getFieldDefinitions($source, $bundle);
      }
      catch (\Throwable) {
        continue;
      }
      if (isset($defs[$field_name])) {
        return $defs[$field_name];
      }
    }
    return NULL;
  }

  /**
   * Bundles media acceptés par l'album.
   *
   * @return string[]
   */
  protected function getAcceptedMediaBundles(): array {
    try {
      $def = $this->entityFieldManager->getFieldDefinitions('node', 'media_album_av')['field_media_album_av_media'] ?? NULL;
      $bundles = $def ? array_keys($def->getSetting('handler_settings')['target_bundles'] ?? []) : [];
      if (!empty($bundles)) {
        return $bundles;
      }
    }
    catch (\Throwable) {
    }
    return ['media_album_av_photo', 'media_album_av_video'];
  }

  /**
   * Devine les vocabulaires depuis la définition de champ.
   */
  public function guessVocabularies(string $source, string $field_id): array {
    $entity_type = $source === 'media' ? 'media' : 'node';
    $bundles = $source === 'media'
      ? ['media_album_av_photo', 'media_album_av_video']
      : ['media_album_av'];
    foreach ($bundles as $bundle) {
      try {
        $defs = $this->entityFieldManager->getFieldDefinitions($entity_type, $bundle);
      }
      catch (\Throwable) {
        continue;
      }
      if (!isset($defs[$field_id])) {
        continue;
      }
      $bundles_setting = $defs[$field_id]->getSetting('handler_settings')['target_bundles'] ?? [];
      if (!empty($bundles_setting)) {
        return array_values((array) $bundles_setting);
      }
    }
    return [];
  }

  /**
   * Libellé lisible d'un niveau.
   */
  protected function buildLevelLabel(string $source, string $field_id): string {
    $label = $field_id;
    try {
      $defs = $this->entityFieldManager->getFieldDefinitions(
        $source === 'media' ? 'media' : 'node',
        $source === 'media' ? 'media_album_av_photo' : 'media_album_av'
      );
      if (isset($defs[$field_id])) {
        $label = (string) $defs[$field_id]->getLabel();
      }
    }
    catch (\Throwable) {
    }
    return ($source === 'media' ? '[M] ' : '[A] ') . $label;
  }

  /**
   * Convertit un field_id nu vers le format préfixé du JSON album.
   */
  protected function toPrefixedField(string $field_id): string {
    $media_hints = ['author', 'auteur', 'moment', 'event'];
    foreach ($media_hints as $hint) {
      if (str_contains(strtolower($field_id), $hint)) {
        return 'media:' . $field_id;
      }
    }
    return 'node:' . $field_id;
  }

}
