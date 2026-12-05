<?php

/**
 * @file
 * Remuxe les vidéos MP4/MOV du stock avec moov en tête (faststart).
 *
 * Sans faststart, le player doit télécharger la FIN du fichier (l'index
 * moov) avant de démarrer, puis re-télécharger depuis le début : sur un
 * fichier de 107 Mo cela représente des dizaines de secondes d'attente.
 * Le remux (-c copy, sans ré-encodage) déplace le moov en tête en quelques
 * secondes, qualité inchangée.
 *
 * Le script télécharge chaque objet S3 en local, applique le faststart via
 * MediaSaver::applyFaststart(), puis ré-upload en place (même URI, même
 * fid). Les entités File/Media sont mises à jour (taille).
 *
 * Usage (from the Drupal root):
 *   vendor/bin/drush php:script web/modules/custom/media_album_av_common/\
 *     scripts/remux_videos_faststart.php
 *   vendor/bin/drush php:script web/modules/custom/media_album_av_common/\
 *     scripts/remux_videos_faststart.php -- --apply
 *   vendor/bin/drush php:script web/modules/custom/media_album_av_common/\
 *     scripts/remux_videos_faststart.php -- --apply --limit=5
 *   vendor/bin/drush php:script web/modules/custom/media_album_av_common/\
 *     scripts/remux_videos_faststart.php -- --apply --fid=7723
 *
 * Without --apply the script only lists videos needing faststart (dry run).
 */

use Drupal\media_album_av_common\Service\MediaSaver;

if (PHP_SAPI !== 'cli') {
  exit("CLI only.\n");
}

if (!\Drupal::hasService('media_album_av_common.media_saver')) {
  exit("The media_album_av_common.media_saver service is not available.\n");
}

$args = $_SERVER['argv'] ?? [];
$apply = in_array('--apply', $args, TRUE);
$limit = 0;
$only_fid = 0;
foreach ($args as $arg) {
  if (str_starts_with($arg, '--limit=')) {
    $limit = max(0, (int) substr($arg, 8));
  }
  if (str_starts_with($arg, '--fid=')) {
    $only_fid = max(0, (int) substr($arg, 6));
  }
}

/** @var \Drupal\media_album_av_common\Service\MediaSaver $saver */
$saver = \Drupal::service('media_album_av_common.media_saver');
$entity_type_manager = \Drupal::entityTypeManager();
$file_storage = $entity_type_manager->getStorage('file');
$file_system = \Drupal::service('file_system');

// Toutes les vidéos MP4/MOV (tous schemes : le faststart profite aussi
// aux fichiers private:// et public://).
$fids = $file_storage->getQuery()
  ->accessCheck(FALSE)
  ->condition('filemime', ['video/mp4', 'video/quicktime', 'video/x-m4v'], 'IN')
  ->sort('fid')
  ->execute();
if ($only_fid > 0) {
  $fids = array_intersect($fids, [$only_fid]);
}
if ($limit > 0) {
  $fids = array_slice($fids, 0, $limit);
}

echo ($apply ? 'APPLY' : 'DRY RUN') . ' - ' . count($fids) . " video files to inspect\n";

$need = 0;
$ok = 0;
$skipped = 0;
$failed = 0;

foreach ($fids as $fid) {
  $file = $file_storage->load($fid);
  if (!$file) {
    continue;
  }
  $uri = $file->getFileUri();
  $size = (int) $file->getSize();
  printf("fid %d: %s (%d Mo) ... ", $fid, $uri, (int) ($size / 1048576));

  // Télécharge en local (nécessaire : ffmpeg travaille sur fichier local).
  $tmp = $file_system->getTempDirectory() . '/faststart-' . $fid . '-' . basename($uri);
  try {
    $data = @file_get_contents($uri);
  }
  catch (\Throwable) {
    $data = FALSE;
  }
  if ($data === FALSE) {
    echo "UNREADABLE\n";
    $failed++;
    continue;
  }
  file_put_contents($tmp, $data);
  unset($data);

  if (!MediaSaver::needsFaststart($tmp)) {
    echo "already faststart, skipped\n";
    @unlink($tmp);
    $skipped++;
    continue;
  }
  $need++;
  if (!$apply) {
    echo "NEEDS faststart\n";
    @unlink($tmp);
    continue;
  }

  // Applique le faststart sur le fichier local.
  if (!$saver->applyFaststart($tmp)) {
    echo "FAILED\n";
    @unlink($tmp);
    $failed++;
    continue;
  }

  // Ré-upload en place (même URI, même fid), met à jour la taille.
  try {
    $file_system->copy($tmp, $uri, \Drupal\Core\File\FileExists::Replace);
    $file->setSize(filesize($tmp));
    $file->save();
    echo "REMUXED\n";
    $ok++;
  }
  catch (\Throwable $e) {
    echo 'UPLOAD FAILED: ' . $e->getMessage() . "\n";
    $failed++;
  }
  @unlink($tmp);
}

echo "---\nneed=$need ok=$ok skipped=$skipped failed=$failed\n";
if (!$apply && $need > 0) {
  echo "Relancez avec --apply pour traiter les fichiers.\n";
}
