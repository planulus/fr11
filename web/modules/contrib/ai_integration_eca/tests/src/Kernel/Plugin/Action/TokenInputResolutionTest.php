<?php

namespace Drupal\Tests\ai_integration_eca\Kernel\Plugin\Action;

use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\OperationType\Embeddings\EmbeddingsInput;
use Drupal\Core\Form\FormState;
use Drupal\eca\Plugin\DataType\DataTransferObject;
use Drupal\entity_test\Entity\EntityTest;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests how the "Token input" field of the AI actions is read.
 *
 * The field names an ECA token, holds a Drupal token, or holds a literal
 * value. The token stack is asked first, and only a name it does not know
 * falls through to replacement.
 *
 * The Embedding action stands in for all of them: it reads "token_input" the
 * way the shared base resolves it, and the Echo provider lets the value that
 * reached the provider be read back.
 *
 * @group ai
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class TokenInputResolutionTest extends AiActionTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('entity_test');
  }

  /**
   * Runs the embedding action and returns the input the provider was handed.
   *
   * @param string $tokenInput
   *   The value to configure in "Token input".
   *
   * @return \Drupal\ai\OperationType\Embeddings\EmbeddingsInput
   *   The captured input.
   */
  protected function captureInput(string $tokenInput): EmbeddingsInput {
    $captured = NULL;
    $this->container->get('event_dispatcher')->addListener(
      PreGenerateResponseEvent::EVENT_NAME,
      static function (PreGenerateResponseEvent $event) use (&$captured): void {
        $captured = $event->getInput();
      }
    );

    /** @var \Drupal\ai_integration_eca\Plugin\Action\Embedding $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_embedding', [
      'token_input' => $tokenInput,
      'token_result' => 'embedding_result',
      'model' => 'echoai__ai',
    ]);
    $action->execute();

    $this->assertInstanceOf(EmbeddingsInput::class, $captured);
    return $captured;
  }

  /**
   * Asserts what the provider receives for a configured value.
   *
   * @param string $expected
   *   The expected prompt.
   * @param string $tokenInput
   *   The value to configure in "Token input".
   */
  protected function assertResolvesTo(string $expected, string $tokenInput): void {
    $this->assertSame($expected, $this->captureInput($tokenInput)->getPrompt());
  }

  /**
   * A bare token name is read from the token stack.
   *
   * This is how every other token field in ECA is filled in, so it is what
   * site builders type here.
   */
  public function testBareTokenName(): void {
    $this->tokenService->addTokenData('my_input', 'Some text to embed.');
    $this->assertResolvesTo('Some text to embed.', 'my_input');
  }

  /**
   * The same token written with brackets resolves to the same value.
   */
  public function testBracketedTokenName(): void {
    $this->tokenService->addTokenData('my_input', 'Some text to embed.');
    $this->assertResolvesTo('Some text to embed.', '[my_input]');
  }

  /**
   * A chained token name resolves through the chain.
   */
  public function testChainedTokenName(): void {
    $this->tokenService->addTokenData('host', $this->createHost());
    $this->assertResolvesTo('Host label', 'host:name');
  }

  /**
   * A chained name written with dots resolves as well.
   *
   * ECA reads "." as ":" in a token name, so this spelling has worked in this
   * field since it existed and has to keep working.
   *
   * @see \Drupal\eca\Token\TokenDecoratorTrait::normalizeKey()
   */
  public function testDottedTokenName(): void {
    $this->tokenService->addTokenData('host', $this->createHost());
    $this->assertResolvesTo('Host label', 'host.name');
  }

  /**
   * A dotted name written with brackets resolves as well.
   */
  public function testBracketedDottedTokenName(): void {
    $this->tokenService->addTokenData('host', $this->createHost());
    $this->assertResolvesTo('Host label', '[host.name]');
  }

  /**
   * A Drupal token that no ECA token shadows is replaced.
   */
  public function testDrupalToken(): void {
    $this->config('system.site')->set('name', 'Example Site')->save();
    $this->assertResolvesTo('Example Site', '[site:name]');
  }

  /**
   * Text typed straight into the field is sent as it stands.
   */
  public function testLiteralText(): void {
    $this->assertResolvesTo('Summarize the following.', 'Summarize the following.');
  }

  /**
   * A single literal word naming no token is sent as it stands.
   *
   * A bare word is a candidate token name, so this covers the fall-through:
   * the lookup coming back empty is what decides it is not a token.
   */
  public function testLiteralWordNamingNoToken(): void {
    $this->assertResolvesTo('elephant', 'elephant');
  }

  /**
   * A literal value may itself contain tokens.
   */
  public function testLiteralValueWithEmbeddedToken(): void {
    $this->tokenService->addTokenData('name', 'world');
    $this->assertResolvesTo('Hello world', 'Hello [name]');
  }

  /**
   * An unconfigured field sends nothing.
   */
  public function testEmptyValue(): void {
    $this->assertResolvesTo('', '');
  }

  /**
   * Structured token data reaches the provider as the token holds it.
   *
   * The value has to come out of the token stack rather than out of a
   * replacement of the configured string: only the token stack hands back the
   * data itself, which is what actions taking a list or a data transfer object
   * pass on.
   */
  public function testStructuredTokenDataReachesTheProvider(): void {
    $dto = DataTransferObject::create([
      'first' => 'alpha',
      'second' => 'beta',
    ]);
    $this->tokenService->addTokenData('my_input', $dto);

    $prompt = $this->captureInput('my_input')->getPrompt();
    $this->assertSame((string) $dto->getString(), $prompt);
    $this->assertStringContainsString('alpha', $prompt);
    $this->assertStringContainsString('beta', $prompt);
    // The name of the token is not what was sent.
    $this->assertStringNotContainsString('my_input', $prompt);
  }

  /**
   * An entity held in a token is read by its ID.
   */
  public function testEntityTokenIsReadById(): void {
    $entity = $this->createHost();
    $this->tokenService->addTokenData('host', $entity);
    $this->assertResolvesTo((string) $entity->id(), 'host');
  }

  /**
   * The field takes tokens as replacement rather than as a reference.
   *
   * A bracketed token and a literal value are both valid here, and the
   * "#eca_token_reference" contract forbids the first of those.
   *
   * @see \Drupal\Tests\ai_integration_eca\Kernel\Plugin\Action\EcaModelTokenFieldTest
   */
  public function testTokenInputUsesTokenReplacement(): void {
    /** @var \Drupal\ai_integration_eca\Plugin\Action\Embedding $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_embedding', [
      'model' => 'echoai__ai',
    ]);
    $form = $action->buildConfigurationForm([], new FormState());

    $this->assertTrue($form['token_input']['#eca_token_replacement']);
    $this->assertArrayNotHasKey('#eca_token_reference', $form['token_input']);
    // The result token names what the action writes to, so it stays a
    // reference and keeps refusing brackets.
    $this->assertTrue($form['token_result']['#eca_token_reference']);
  }

  /**
   * Creates a saved test entity with a known label.
   *
   * @return \Drupal\entity_test\Entity\EntityTest
   *   The entity.
   */
  protected function createHost(): EntityTest {
    $entity = EntityTest::create(['name' => 'Host label']);
    $entity->save();
    return $entity;
  }

}
