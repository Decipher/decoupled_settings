<?php

declare(strict_types=1);

namespace Drupal\Tests\decoupled_settings\Kernel;

use Drupal\consumers\Entity\Consumer;
use Drupal\consumers\Entity\ConsumerInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\Core\Form\FormState;
use Drupal\Core\Routing\RouteMatch;
use Drupal\decoupled_settings\Form\SettingsForm;
use Drupal\decoupled_settings\Hook\DecoupledSettingsHooks;
use Drupal\decoupled_settings\SettingsResolver;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Routing\Route;

/**
 * Tests the hook implementations in process.
 *
 * The admin UI test proves these hooks in a browser, but that code runs in
 * the webserver process, so it is not measured. These tests call the hooks
 * the way core and Consumers do.
 *
 * @group decoupled_settings
 */
#[Group('decoupled_settings')]
#[RunTestsInSeparateProcesses]
class HooksTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'image',
    'serialization',
    'jsonapi',
    'consumers',
    'decoupled_settings',
  ];

  /**
   * A consumer that overrides two settings.
   */
  protected ConsumerInterface $consumer;

  /**
   * The ID of the last test user.
   */
  protected int $lastUid = 1;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('consumer');
    $this->installConfig(['system', 'decoupled_settings']);

    $this->consumer = Consumer::create([
      'label' => 'Frontend',
      'client_id' => 'frontend',
      SettingsResolver::OVERRIDE_FIELD => [
        'system.site:name' => 'Frontend site',
        'system.site:slogan' => 'Frontend slogan',
      ],
    ]);
    $this->consumer->save();
  }

  /**
   * Makes a user with the given permissions the current user.
   *
   * @param string[] $permissions
   *   The permissions to grant.
   */
  protected function actAs(array $permissions): void {
    // User 1 bypasses permission checks, so the test users start at 2.
    $this->setUpCurrentUser(['uid' => ++$this->lastUid], $permissions);
  }

  /**
   * Help text is given for the module's two pages and nothing else.
   */
  public function testHelp(): void {
    $module_handler = $this->container->get('module_handler');
    $route_match = new RouteMatch('decoupled_settings.settings', new Route('/'));

    $settings = $module_handler->invoke('decoupled_settings', 'help', ['decoupled_settings.settings', $route_match]);
    $this->assertIsString($settings);
    $this->assertStringContainsString('Only the config objects on the exposure list can be read', $settings);

    $overrides = $module_handler->invoke('decoupled_settings', 'help', ['decoupled_settings.consumer_overrides', $route_match]);
    $this->assertIsString($overrides);
    $this->assertStringContainsString('A consumer overrides only the settings it names', $overrides);

    $this->assertNull($module_handler->invoke('decoupled_settings', 'help', ['system.admin', $route_match]));
  }

  /**
   * The override field is added to consumers only.
   */
  public function testBaseFieldInfo(): void {
    $field_manager = $this->container->get('entity_field.manager');

    $consumer_fields = $field_manager->getBaseFieldDefinitions('consumer');
    $this->assertArrayHasKey(SettingsResolver::OVERRIDE_FIELD, $consumer_fields);
    $this->assertSame('decoupled_settings_overrides', $consumer_fields[SettingsResolver::OVERRIDE_FIELD]->getType());
    $this->assertTrue($consumer_fields[SettingsResolver::OVERRIDE_FIELD]->getFieldStorageDefinition()->isRevisionable());

    $user_fields = $field_manager->getBaseFieldDefinitions('user');
    $this->assertArrayNotHasKey(SettingsResolver::OVERRIDE_FIELD, $user_fields);
  }

  /**
   * The consumer list gains an Overrides column with each consumer's count.
   */
  public function testConsumerListColumn(): void {
    $this->actAs(['administer consumer entities']);
    $list_builder = $this->container->get('entity_type.manager')->getListBuilder('consumer');
    $this->assertInstanceOf(EntityListBuilder::class, $list_builder);

    $header = $list_builder->buildHeader();
    $this->assertSame('Overrides', (string) $header['decoupled_settings']);

    $row = $list_builder->buildRow($this->consumer);
    $this->assertSame('2', $row['decoupled_settings']['data']['#markup']);

    $plain = Consumer::create(['label' => 'Plain', 'client_id' => 'plain']);
    $plain->save();
    $row = $list_builder->buildRow($plain);
    $this->assertSame('0', $row['decoupled_settings']['data']['#markup']);

    // A row without a consumer counts nothing rather than failing.
    $data = [];
    $context = ['type' => 'row'];
    $this->container->get('module_handler')->alter('consumers_list', $data, $context);
    $this->assertSame('0', $data['decoupled_settings']['data']['#markup']);
  }

  /**
   * The Settings operation is offered to settings admins on consumers only.
   */
  public function testEntityOperation(): void {
    $module_handler = $this->container->get('module_handler');

    $this->actAs(['administer consumer entities']);
    $cacheability = new CacheableMetadata();
    $operations = $module_handler->invokeAll('entity_operation', [$this->consumer, $cacheability]);
    $this->assertArrayNotHasKey('decoupled_settings', $operations);
    // The answer depends on permissions, even when it is no.
    $this->assertContains('user.permissions', $cacheability->getCacheContexts());

    $this->actAs(['administer consumer entities', 'administer decoupled settings']);
    $operations = $module_handler->invokeAll('entity_operation', [$this->consumer, new CacheableMetadata()]);
    $this->assertArrayHasKey('decoupled_settings', $operations);
    $this->assertSame('Settings', (string) $operations['decoupled_settings']['title']);
    $this->assertSame(15, $operations['decoupled_settings']['weight']);
    $this->assertSame(
      '/admin/config/services/consumer/' . $this->consumer->id() . '/decoupled-settings',
      $operations['decoupled_settings']['url']->toString()
    );

    // Drupal 10 calls the hook without a cacheability collector.
    $operations = $module_handler->invokeAll('entity_operation', [$this->consumer]);
    $this->assertArrayHasKey('decoupled_settings', $operations);

    // Other entity types get nothing.
    $operations = $module_handler->invokeAll('entity_operation', [$this->container->get('current_user')->getAccount()]);
    $this->assertArrayNotHasKey('decoupled_settings', $operations);
  }

  /**
   * The consumer edit form points settings admins at the overrides form.
   */
  public function testConsumerFormPointer(): void {
    $entity_form_builder = $this->container->get('entity.form_builder');

    $this->actAs(['administer consumer entities']);
    $form = $entity_form_builder->getForm($this->consumer, 'edit');
    $this->assertArrayNotHasKey('decoupled_settings', $form);

    $this->actAs(['administer consumer entities', 'administer decoupled settings']);
    $form = $entity_form_builder->getForm($this->consumer, 'edit');
    $this->assertArrayHasKey('decoupled_settings', $form);
    $this->assertSame('details', $form['decoupled_settings']['#type']);
    $this->assertSame('This consumer overrides 2 settings.', (string) $form['decoupled_settings']['summary']['#markup']);
    $this->assertSame(
      '/admin/config/services/consumer/' . $this->consumer->id() . '/decoupled-settings',
      $form['decoupled_settings']['link']['#url']->toString()
    );

    // A consumer that is not saved yet has no overrides form to link to.
    $form = $entity_form_builder->getForm(Consumer::create(['label' => 'New']), 'add');
    $this->assertArrayNotHasKey('decoupled_settings', $form);

    // A form object that is not an entity form is left alone.
    $form = [];
    $form_state = new FormState();
    $form_state->setFormObject(SettingsForm::create($this->container));
    $form_id = 'consumer_form';
    $this->container->get('module_handler')->alter(['form', 'form_consumer_form'], $form, $form_state, $form_id);
    $this->assertArrayNotHasKey('decoupled_settings', $form);
  }

  /**
   * The Drupal 10 functions give the same results as the hook class.
   *
   * Drupal 11.1 and later skip the LegacyHook functions, so this calls them
   * directly. Drupal 10 runs only these.
   */
  public function testLegacyFunctionsDelegate(): void {
    $this->actAs(['administer consumer entities', 'administer decoupled settings']);
    $hooks = $this->container->get(DecoupledSettingsHooks::class);
    $route_match = new RouteMatch('decoupled_settings.settings', new Route('/'));

    $this->assertSame(
      $hooks->help('decoupled_settings.settings', $route_match),
      decoupled_settings_help('decoupled_settings.settings', $route_match)
    );

    $entity_type = $this->container->get('entity_type.manager')->getDefinition('consumer');
    $this->assertSame(
      array_keys($hooks->entityBaseFieldInfo($entity_type)),
      array_keys(decoupled_settings_entity_base_field_info($entity_type))
    );

    $data = [];
    decoupled_settings_consumers_list_alter($data, ['type' => 'row', 'entity' => $this->consumer]);
    $this->assertSame('2', $data['decoupled_settings']['data']['#markup']);

    $cacheability = new CacheableMetadata();
    $operations = decoupled_settings_entity_operation($this->consumer, $cacheability);
    $this->assertArrayHasKey('decoupled_settings', $operations);
    $this->assertContains('user.permissions', $cacheability->getCacheContexts());

    $form = [];
    $form_state = new FormState();
    $form_state->setFormObject($this->container->get('entity_type.manager')->getFormObject('consumer', 'edit')->setEntity($this->consumer));
    decoupled_settings_form_consumer_form_alter($form, $form_state);
    $this->assertArrayHasKey('decoupled_settings', $form);
  }

}
