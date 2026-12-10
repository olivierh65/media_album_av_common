<?php

namespace Drupal\Tests\media_album_av_common\Unit\Service;

use Drupal\Core\Session\AccountInterface;
use Drupal\media_album_av_common\Service\AlbumMediaAccessService;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the album media access service link-restriction helper.
 *
 * @coversDefaultClass \Drupal\media_album_av_common\Service\AlbumMediaAccessService
 * @group media_album_av_common
 */
class AlbumMediaAccessServiceTest extends UnitTestCase {

  /**
   * Builds a mock account.
   */
  protected function createAccount(array $roles, int $uid = 42, bool $bypass = FALSE): AccountInterface {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn($uid);
    $account->method('getRoles')->willReturn($roles);
    $account->method('hasPermission')->willReturn($bypass);
    return $account;
  }

  /**
   * @covers ::matchesLinkRestrictions
   */
  public function testMatchesLinkRestrictions(): void {
    $member = $this->createAccount(['authenticated', 'membre_actif']);
    // No restriction: public.
    $this->assertTrue(AlbumMediaAccessService::matchesLinkRestrictions([], [], TRUE, $member));
    $this->assertTrue(AlbumMediaAccessService::matchesLinkRestrictions([], [], NULL, $member));
    // Gallery flag.
    $this->assertFalse(AlbumMediaAccessService::matchesLinkRestrictions([], [], FALSE, $member));
    $this->assertTrue(AlbumMediaAccessService::matchesLinkRestrictions([], [], FALSE, $member, FALSE));
    // Role restriction.
    $this->assertTrue(AlbumMediaAccessService::matchesLinkRestrictions(['membre_actif'], [], TRUE, $member));
    $this->assertFalse(AlbumMediaAccessService::matchesLinkRestrictions(['admin'], [], TRUE, $member));
    // User restriction.
    $this->assertTrue(AlbumMediaAccessService::matchesLinkRestrictions([], [42], TRUE, $member));
    $this->assertFalse(AlbumMediaAccessService::matchesLinkRestrictions([], [7], TRUE, $member));
    // Bypass permission wins over everything.
    $bypass = $this->createAccount([], 1, TRUE);
    $this->assertTrue(AlbumMediaAccessService::matchesLinkRestrictions(['admin'], [7], FALSE, $bypass));
  }

}
