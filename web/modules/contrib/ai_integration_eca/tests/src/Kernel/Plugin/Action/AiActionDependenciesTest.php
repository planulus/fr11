<?php

namespace Drupal\Tests\ai_integration_eca\Kernel\Plugin\Action;

use Drupal\eca\Entity\Eca;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for dependency calculation of AI actions.
 *
 * The other action tests build actions through the action manager only, which
 * never reaches ::calculateDependencies(). That is the coverage gap this class
 * closes: ECA exposes its events, conditions and actions as plugin collections
 * (\Drupal\eca\Entity\Eca::getPluginCollections()), so
 * \Drupal\Core\Config\Entity\ConfigEntityBase::calculateDependencies() calls
 * ::calculateDependencies() on every plugin in the model, via
 * \Drupal\Core\Plugin\PluginDependencyTrait and with no try/catch anywhere on
 * the chain. Two untrusted callers reach it: any normal save of the ECA config
 * entity, and \Drupal\Core\Config\ConfigManager, which recalculates the
 * dependencies of every affected config entity while a module is being
 * uninstalled. An action that throws there therefore breaks more than itself -
 * it can abort a site-wide module uninstall.
 *
 * Deliberately NOT covered, because these paths are safe by design: config
 * import (\Drupal\Core\Config\Entity\ConfigEntityBase::preSave() skips the
 * calculation while ::isSyncing()), and config/install plus recipes
 * (\Drupal\Core\Config\ConfigInstaller::createConfiguration() saves with
 * ::trustData(), which \Drupal\eca\Entity\Eca::calculateDependencies() honors
 * by returning early). A model carrying an empty "model" value therefore
 * imports cleanly and only detonates on the next untrusted save.
 *
 * Two actions are used deliberately:
 * - "Moderation" for the plugin-level assertions, because it is the leanest
 *   AiActionBase subclass and therefore pins the base class behavior with
 *   nothing else in the way.
 * - "Chat" for the config entity saves, because it is the one action shipping
 *   an action.configuration.* schema, which lets these tests keep Drupal's
 *   strict config schema checking enabled.
 *
 * @group ai
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class AiActionDependenciesTest extends AiActionTestBase {

  /**
   * Calculates the dependencies of a Moderation action for a model string.
   *
   * @param array $configuration
   *   The action configuration to apply.
   *
   * @return array
   *   The calculated dependencies.
   */
  protected function moderationDependencies(array $configuration): array {
    /** @var \Drupal\ai_integration_eca\Plugin\Action\Moderation $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_moderation', $configuration);

    return $action->calculateDependencies();
  }

  /**
   * Builds an ECA config entity holding a single Chat action.
   *
   * The entity "label" property is set even though the current eca release
   * dropped it from config_export and reads the label from the modeler_api
   * third party setting instead: on the previous major it is still a
   * non-nullable typed string that is exported. Leaving it unset there is
   * not caught on save - \Drupal\Core\Config\Entity\ConfigEntityBase::get()
   * will coalesce the never initialized property to NULL and store that -
   * but the next load assigns that NULL straight back onto the typed
   * property and throws a TypeError. Setting it is harmless on the current
   * release, where the property no longer exists and is not exported.
   *
   * @param string $id
   *   The ID of the ECA config entity.
   * @param string $model
   *   The value for the "model" configuration of the AI action.
   *
   * @return \Drupal\eca\Entity\Eca
   *   The unsaved ECA config entity.
   */
  protected function ecaConfigWithModel(string $id, string $model): Eca {
    return Eca::create([
      'langcode' => 'en',
      'status' => TRUE,
      'id' => $id,
      'label' => 'AI action dependencies',
      'weight' => 0,
      'template' => FALSE,
      'events' => [],
      'conditions' => [],
      'gateways' => [],
      'actions' => [
        'ai_chat' => [
          'plugin' => 'ai_integration_eca_execute_chat',
          'label' => 'Chat',
          'configuration' => [
            'model' => $model,
            'token_result' => 'result',
            'config' => '',
            'prompt' => 'Tell me something.',
            'schema' => '',
          ],
          'successors' => [],
        ],
      ],
    ]);
  }

  /**
   * An empty model contributes no dependency and does not throw.
   *
   * Regression guard: ::calculateDependencies() used to call ::getModelData()
   * unconditionally, which throws an \InvalidArgumentException for the empty
   * default model.
   */
  public function testEmptyModelAddsNoDependency(): void {
    $this->assertSame([], $this->moderationDependencies(['model' => '']));
  }

  /**
   * An unset model contributes no dependency and does not throw.
   *
   * The model key then comes from ::defaultConfiguration(), but a subclass
   * dropping it entirely must not fatal either.
   */
  public function testUnsetModelAddsNoDependency(): void {
    $this->assertSame([], $this->moderationDependencies([]));
  }

  /**
   * A model naming an uninstalled provider contributes no dependency.
   *
   * Regression guard: the provider definition used to be looked up with the
   * default $exception_on_invalid = TRUE, so a model naming a provider whose
   * module is absent threw a PluginNotFoundException.
   */
  public function testMissingProviderAddsNoDependency(): void {
    $dependencies = $this->moderationDependencies([
      'model' => 'ai_integration_eca_absent_provider__some_model',
    ]);

    $this->assertSame([], $dependencies);
  }

  /**
   * A malformed model string contributes no dependency.
   *
   * The value is not the expected "provider_id__model_id" shape, so no
   * provider can be derived from it.
   */
  public function testMalformedModelAddsNoDependency(): void {
    $this->assertSame([], $this->moderationDependencies(['model' => 'echoai']));
  }

  /**
   * A valid model still contributes its provider module as a dependency.
   *
   * The counterpart to the guards above: skipping the dependency must only
   * happen when it genuinely cannot be determined, never for a valid model.
   * This assertion is also what proves the guards are not vacuous.
   */
  public function testValidModelAddsProviderDependency(): void {
    $dependencies = $this->moderationDependencies(['model' => 'echoai__ai']);

    // EchoAI is provided by the ai_test module.
    $this->assertSame(['module' => ['ai_test']], $dependencies);
  }

  /**
   * An ECA config entity with an unselected model can be saved.
   *
   * This is the failure reported for the issue: saving or importing any ECA
   * model containing an AI action whose model has not been picked yet failed
   * outright.
   */
  public function testSaveEcaConfigEntityWithEmptyModel(): void {
    $eca = $this->ecaConfigWithModel('ai_empty_model', '');

    $eca->save();

    $this->assertFalse($eca->isNew());
    $saved = Eca::load('ai_empty_model');
    $this->assertNotNull($saved);
    // No provider can be derived, so no provider module is depended upon.
    $this->assertNotContains('ai_test', $saved->getDependencies()['module'] ?? []);
  }

  /**
   * An ECA config entity naming an uninstalled provider can be saved.
   */
  public function testSaveEcaConfigEntityWithMissingProvider(): void {
    $eca = $this->ecaConfigWithModel('ai_missing_provider', 'ai_integration_eca_absent_provider__some_model');

    $eca->save();

    $this->assertFalse($eca->isNew());
    $saved = Eca::load('ai_missing_provider');
    $this->assertNotNull($saved);
    $this->assertNotContains(
      'ai_integration_eca_absent_provider',
      $saved->getDependencies()['module'] ?? [],
    );
  }

  /**
   * The module uninstall path recalculates dependencies without throwing.
   *
   * This is the strongest form of the bug, and the reason the fix is not merely
   * cosmetic. \Drupal\Core\Config\ConfigManager::uninstall() asks
   * ::getConfigEntitiesToChangeOnDependencyRemoval() which config entities are
   * affected, and that method calls ::calculateDependencies() on every
   * entity it can fix, untrusted and uncaught. A single unconfigured AI
   * action in any model on the site could therefore abort
   * "drush pm:uninstall" for a module that has nothing to do with AI.
   *
   * The model is installed with ::trustData() on purpose: that is how it
   * arrives from config/install, a recipe or a config import, it
   * deliberately skips dependency calculation, and it keeps this test's
   * setup working even against the unfixed code. The declared modeler_api
   * dependency and matching third party settings are what make the model
   * turn up as a fixable dependent.
   */
  public function testDependencyRemovalWithEmptyModel(): void {
    $eca = $this->ecaConfigWithModel('ai_uninstall_path', '');
    $eca->setThirdPartySetting('modeler_api', 'label', 'Unconfigured AI action');
    $eca->set('dependencies', ['module' => ['modeler_api']]);
    $eca->trustData()->save();

    // Confirm the premise: the model imported cleanly and really does depend on
    // the module that is about to be removed.
    $stored = Eca::load('ai_uninstall_path');
    $this->assertNotNull($stored);
    $this->assertContains('modeler_api', $stored->getDependencies()['module'] ?? []);

    /** @var \Drupal\Core\Config\ConfigManagerInterface $configManager */
    $configManager = \Drupal::service('config.manager');
    $affected = $configManager->getConfigEntitiesToChangeOnDependencyRemoval('module', ['modeler_api']);

    $ids = static function (array $entities): array {
      return array_map(static fn ($entity) => $entity->id(), $entities);
    };

    // Dropping the modeler_api third party settings fixes the model, so
    // it lands in "update" - which is precisely the branch that
    // recalculates its dependencies, and where the unguarded
    // ::getModelData() used to throw.
    $this->assertContains('ai_uninstall_path', $ids($affected['update']));
    $this->assertNotContains('ai_uninstall_path', $ids($affected['delete']));
  }

  /**
   * Saving an ECA config entity records the provider module dependency.
   *
   * Guards the two saves above against passing for the wrong reason: if ECA
   * skipped dependency calculation on save altogether, they would be vacuous
   * while this test would fail.
   */
  public function testSaveEcaConfigEntityWithValidModel(): void {
    $eca = $this->ecaConfigWithModel('ai_valid_model', 'echoai__ai');

    $eca->save();

    $saved = Eca::load('ai_valid_model');
    $this->assertNotNull($saved);
    // EchoAI is provided by the ai_test module.
    $this->assertContains('ai_test', $saved->getDependencies()['module'] ?? []);
  }

}
