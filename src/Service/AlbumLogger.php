<?php

namespace Drupal\media_album_av_common\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\RfcLogLevel;

/**
 * Logger centralisé pour l'écosystème Media Album.
 *
 * Un seul setting (media_album_av.settings:log_levels) pilote le niveau
 * minimal par canal : debug, info, notice, warning, error. Les appels sous
 * le seuil sont ignorés AVANT d'écrire en watchdog — fini les READRANGE
 * debug qui noient les logs en production.
 *
 * Canaux connus : media_album_av, media_album_av_common, media_album_s3.
 * Tout autre canal passe en direct (comportement Drupal natif).
 */
class AlbumLogger {

  /**
   * Niveaux proposés dans le formulaire (clé => libellé).
   *
   * @var array<string, string>
   */
  const LEVELS = [
    'debug' => 'Debug (tout)',
    'info' => 'Info et plus',
    'notice' => 'Notice et plus',
    'warning' => 'Avertissements et erreurs',
    'error' => 'Erreurs uniquement',
    'none' => 'Aucun log',
  ];

  /**
   * Canaux pilotés par le setting.
   *
   * @var string[]
   */
  const CHANNELS = [
    'media_album_av',
    'media_album_av_common',
    'media_album_s3',
  ];

  /**
   * Correspondance nom => sévérité RFC (plus petit = plus grave).
   *
   * @var array<string, int>
   */
  protected static array $severity = [
    'emergency' => RfcLogLevel::EMERGENCY,
    'alert' => RfcLogLevel::ALERT,
    'critical' => RfcLogLevel::CRITICAL,
    'error' => RfcLogLevel::ERROR,
    'warning' => RfcLogLevel::WARNING,
    'notice' => RfcLogLevel::NOTICE,
    'info' => RfcLogLevel::INFO,
    'debug' => RfcLogLevel::DEBUG,
  ];

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected LoggerChannelFactoryInterface $loggerFactory,
  ) {}

  /**
   * Niveau minimal configuré pour un canal.
   */
  public function getMinLevel(string $channel): string {
    try {
      $levels = $this->configFactory->get('media_album_av.settings')->get('log_levels') ?? [];
    }
    catch (\Throwable) {
      $levels = [];
    }
    $level = $levels[$channel] ?? 'debug';
    return isset(self::LEVELS[$level]) ? $level : 'debug';
  }

  /**
   * TRUE si le message doit être journalisé.
   */
  public function isEnabled(string $channel, string $level): bool {
    if (!in_array($channel, self::CHANNELS, TRUE)) {
      return TRUE;
    }
    $min = $this->getMinLevel($channel);
    if ($min === 'none') {
      return FALSE;
    }
    if ($min === 'debug') {
      return TRUE;
    }
    $wanted = self::$severity[$level] ?? RfcLogLevel::DEBUG;
    $threshold = self::$severity[$min] ?? RfcLogLevel::DEBUG;
    // RfcLogLevel : 0 = emergency … 7 = debug. On log si aussi grave ou
    // plus grave que le seuil.
    return $wanted <= $threshold;
  }

  /**
   * Journalise si le niveau est activé pour le canal.
   */
  public function log(string $channel, string $level, string $message, array $context = []): void {
    if (!$this->isEnabled($channel, $level)) {
      return;
    }
    try {
      $this->loggerFactory->get($channel)->log($level, $message, $context);
    }
    catch (\Throwable) {
    }
  }

  public function debug(string $channel, string $message, array $context = []): void {
    $this->log($channel, 'debug', $message, $context);
  }

  public function info(string $channel, string $message, array $context = []): void {
    $this->log($channel, 'info', $message, $context);
  }

  public function notice(string $channel, string $message, array $context = []): void {
    $this->log($channel, 'notice', $message, $context);
  }

  public function warning(string $channel, string $message, array $context = []): void {
    $this->log($channel, 'warning', $message, $context);
  }

  public function error(string $channel, string $message, array $context = []): void {
    $this->log($channel, 'error', $message, $context);
  }

}
