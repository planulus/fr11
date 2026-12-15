<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Service;

use Drupal\Core\PrivateKey;
use Drupal\Core\Site\Settings;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\Service\PayloadSealer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Pins the seal: a record only this site could have written.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[CoversClass(PayloadSealer::class)]
class PayloadSealerTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    new Settings(['hash_salt' => 'test-salt']);
  }

  /**
   * A sealer keyed with the given private key.
   */
  private function sealer(string $privateKey = 'k1'): PayloadSealer {
    $key = $this->prophesize(PrivateKey::class);
    $key->get()->willReturn($privateKey);
    return new PayloadSealer($key->reveal());
  }

  /**
   * A sealed payload reads back as written.
   *
   * Covers spec-registry: RT-TOOL-13 (the binding travels sealed).
   */
  public function testSealedPayloadRoundTrips(): void {
    $payload = ['port' => 'tools', 'refs' => [['source' => 'node', 'node_id' => 'a']]];
    $sealed = $this->sealer()->seal($payload);

    $this->assertSame($payload, $sealed['payload']);
    $this->assertSame($payload, $this->sealer()->unseal($sealed));
  }

  /**
   * A changed payload, a changed seal, a foreign key, or garbage all fail.
   */
  public function testTamperedOrForeignRecordsFail(): void {
    $sealer = $this->sealer();
    $sealed = $sealer->seal(['port' => 'tools']);

    $tampered = $sealed;
    $tampered['payload']['port'] = 'other';
    $this->assertNull($sealer->unseal($tampered));

    $badSeal = $sealed;
    $badSeal['seal'] = 'x' . $sealed['seal'];
    $this->assertNull($sealer->unseal($badSeal));

    $this->assertNull($this->sealer('k2')->unseal($sealed), 'A different private key does not verify.');

    $this->assertNull($sealer->unseal(['port' => 'tools']), 'An unsealed record is not lifted.');
    $this->assertNull($sealer->unseal('nonsense'));
    $this->assertNull($sealer->unseal(NULL));
  }

}
