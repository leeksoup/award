<?php

declare(strict_types=1);

namespace Drupal\Tests\webform_brevo\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Config\MemoryStorage;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\webform\WebformInterface;
use Drupal\webform\WebformMessageManagerInterface;
use Drupal\webform\WebformSubmissionInterface;
use Drupal\webform_brevo\BrevoContactClient;
use Drupal\webform_brevo\Plugin\WebformHandler\WebformBrevoHandler;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Tests settings-page safety and submission handling using the real SDK.
 *
 * @group webform_brevo
 */
final class WebformBrevoHandlerTest extends TestCase {

  private ?ContainerInterface $previousContainer;

  protected function setUp(): void {
    parent::setUp();
    $this->previousContainer = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $fields = $this->createMock(EntityFieldManagerInterface::class);
    $fields->method('getBaseFieldDefinitions')->willReturn([]);
    $container->set('entity_field.manager', $fields);
    \Drupal::setContainer($container);
  }

  protected function tearDown(): void {
    if ($this->previousContainer !== NULL) {
      \Drupal::setContainer($this->previousContainer);
    }
    else {
      \Drupal::unsetContainer();
    }
    parent::tearDown();
  }

  /**
   * Summary rendering must neither query Brevo nor expose the API key.
   */
  public function testSummaryIsOfflineAndOmitsCredentials(): void {
    $handler = $this->handler([], ['api_key' => 'private-test-key']);
    ob_start();
    try {
      $summary = $handler->getSummary();
      self::assertSame('', ob_get_contents());
    }
    finally {
      ob_end_clean();
    }
    self::assertSame('Brevo list ID: 7', $summary['list']['#plain_text']);
    self::assertStringNotContainsString('private-test-key', json_encode($summary, JSON_THROW_ON_ERROR));
    self::assertNull($handler->failure);
  }

  /**
   * Handler settings remain editable without contacting Brevo.
   */
  public function testConfigurationFormIsOffline(): void {
    $handler = $this->handler([], ['api_key' => 'disabled-test-key']);
    $handler->getWebform()->method('hasManagedFile')->willReturn(TRUE);
    $form = $handler->buildConfigurationForm([], new FormState());
    self::assertSame('disabled-test-key', $form['brevo']['api_key']['#default_value']);
    self::assertTrue($form['brevo']['api_key']['#required']);
    self::assertFalse($form['brevo']['api_key']['#disabled']);
    self::assertSame(7, $form['brevo']['list_id']['#default_value']);
    self::assertArrayNotHasKey('list_msg', $form['brevo']);
    self::assertArrayHasKey('managed_file_message', $form['submission_data']);
  }

  /**
   * The Brevo form validates without Remote Post's custom-options element.
   *
   * @dataProvider listIdProvider
   */
  public function testConfigurationValidationUsesBrevoFields(string $list_id, bool $valid): void {
    $handler = $this->handler([]);
    $state = (new FormState())->setValues(['list_id' => $list_id]);
    $form = ['settings' => $handler->buildConfigurationForm([], $state)];
    self::assertArrayNotHasKey('custom_options', $form['settings']['additional']);
    $handler->validateConfigurationForm($form, $state);
    self::assertSame(!$valid, isset($state->getErrors()['list_id']));
  }

  public static function listIdProvider(): array {
    return [
      'positive ID' => ['7', TRUE],
      'zero' => ['0', FALSE],
      'negative' => ['-1', FALSE],
      'non-numeric' => ['not-a-list', FALSE],
      'fractional' => ['7.5', FALSE],
    ];
  }

  /**
   * Overrides stay out of the settings form and serialized configuration.
   *
   * @dataProvider externalKeyProvider
   */
  public function testExternalKeyIsHiddenAndNotPersisted(string $key, bool $module_override): void {
    $overrides = ['handlers' => ['brevo' => ['settings' => ['api_key' => $key]]]];
    // Also simulate a plugin initialized from already-overridden config.
    $handler = $this->handler([], ['api_key' => 'loaded-secret'], overrides: $overrides, module_override: $module_override);
    $form = $handler->buildConfigurationForm([], new FormState());
    $field = $form['brevo']['api_key'];
    self::assertSame('', $field['#default_value']);
    self::assertFalse($field['#required']);
    self::assertTrue($field['#disabled']);
    self::assertStringContainsString('Managed externally', $field['#description']);
    self::assertStringNotContainsString('loaded-secret', json_encode($form, JSON_THROW_ON_ERROR));
    if ($key !== '') {
      self::assertStringNotContainsString($key, json_encode($form, JSON_THROW_ON_ERROR));
    }
    self::assertSame('', $handler->getConfiguration()['settings']['api_key']);

    // A forged input value must not defeat the disabled field.
    $state = (new FormState())->setValues(['api_key' => 'forged-secret', 'list_id' => '19']);
    $handler->validateConfigurationForm($form, $state);
    self::assertSame([], $state->getErrors());
    $handler->submitConfigurationForm($form, $state);
    self::assertSame('', $state->getValue('api_key'));
    $configuration = $handler->getConfiguration();
    self::assertSame('', $configuration['settings']['api_key']);
    self::assertSame(19, $configuration['settings']['list_id']);
    $export = json_encode($configuration, JSON_THROW_ON_ERROR);
    self::assertStringNotContainsString('loaded-secret', $export);
    self::assertStringNotContainsString('forged-secret', $export);
    if ($key !== '') {
      self::assertStringNotContainsString($key, $export);
    }
  }

  public static function externalKeyProvider(): array {
    return [
      'settings override' => ['external-file-key', FALSE],
      'module override' => ['external-module-key', TRUE],
      'empty settings override' => ['', FALSE],
    ];
  }

  /**
   * Effective overrides are used even after saving an empty stored value.
   */
  public function testExternalKeyStillDeliversAfterSettingsSave(): void {
    $history = [];
    $handler = $this->handler([new Response(204)], ['api_key' => 'stale-stored-key'], $history,
      ['handlers' => ['brevo' => ['settings' => ['api_key' => 'file-key']]]]);
    $form = $handler->buildConfigurationForm([], new FormState());
    $state = (new FormState())->setValues(['list_id' => '9']);
    $handler->submitConfigurationForm($form, $state);
    self::assertSame('', $handler->getConfiguration()['settings']['api_key']);
    $submission = $this->createMock(WebformSubmissionInterface::class);
    $submission->method('getData')->willReturn([]);
    $handler->deliver('completed', $submission);
    self::assertSame('file-key', $history[0]['request']->getHeaderLine('api-key'));
    self::assertSame([9], json_decode((string) $history[0]['request']->getBody(), TRUE)['listIds']);
    self::assertNull($handler->failure);
  }

  /**
   * An empty external key never falls back to a stale database credential.
   */
  public function testEmptyOverridePreventsCredentialFallback(): void {
    $handler = $this->handler([], ['api_key' => 'stale-stored-key'],
      overrides: ['handlers' => ['brevo' => ['settings' => ['api_key' => '']]]]);
    $handler->deliver('completed', $this->createMock(WebformSubmissionInterface::class));
    self::assertSame(503, $handler->failure->getStatusCode());
  }

  /**
   * Overrides for other instances and fields do not disable this key field.
   */
  public function testUnrelatedOverridesPreserveLocalKeyEditing(): void {
    $handler = $this->handler([], overrides: ['handlers' => [
      'brevo' => ['settings' => ['list_id' => 99]],
      'another_brevo' => ['settings' => ['api_key' => 'other-key']],
    ]]);
    $form = $handler->buildConfigurationForm([], new FormState());
    self::assertTrue($form['brevo']['api_key']['#required']);
    self::assertFalse($form['brevo']['api_key']['#disabled']);
    $state = (new FormState())->setValues(['api_key' => 'replacement-local-key', 'list_id' => '8']);
    $handler->submitConfigurationForm($form, $state);
    self::assertSame('replacement-local-key', $handler->getConfiguration()['settings']['api_key']);
  }

  /**
   * Disabled submission states must not make any remote requests.
   */
  public function testDisabledStatesDoNotCallBrevo(): void {
    $handler = $this->handler([], ['completed_do' => FALSE]);
    $submission = $this->createMock(WebformSubmissionInterface::class);
    foreach (['completed', 'updated', 'deleted', 'draft_created'] as $state) {
      $handler->deliver($state, $submission);
    }
    self::assertNull($handler->failure);
  }

  /**
   * Optional metadata can be absent without warnings or notices.
   */
  public function testContactMappingAndQuietSuccess(): void {
    $history = [];
    $handler = $this->handler([new Response(204)], ['debug' => TRUE], $history);
    $handler->data = ['email' => 'learner@example.com', 'first_name' => 'Test', 'last_name' => 'Learner'];
    $submission = $this->createMock(WebformSubmissionInterface::class);
    $submission->method('getData')->willReturn([]);
    ob_start();
    try {
      $handler->deliver('completed', $submission);
      self::assertSame('', ob_get_contents());
    }
    finally {
      ob_end_clean();
    }
    $payload = json_decode((string) $history[0]['request']->getBody(), TRUE);
    self::assertSame('learner@example.com', $payload['email']);
    self::assertSame([7], $payload['listIds']);
    self::assertTrue($payload['updateEnabled']);
    self::assertSame(['FIRSTNAME' => 'Test', 'LASTNAME' => 'Learner'], $payload['attributes']);
    self::assertNull($handler->failure);
  }

  /**
   * A disabled key follows Webform's controlled error path.
   */
  public function testUnauthorizedResponseIsHandled(): void {
    $handler = $this->handler([new Response(401, [], '{"message":"API Key is not enabled","code":"unauthorized"}')]);
    $submission = $this->createMock(WebformSubmissionInterface::class);
    $handler->deliver('completed', $submission);
    self::assertSame(401, $handler->failure->getStatusCode());
    self::assertSame('completed', $handler->failureState);
    self::assertStringContainsString('HTTP 401', $handler->failureMessage);
    self::assertStringNotContainsString('private-test-key', $handler->failureMessage);
    self::assertStringNotContainsString('learner@example.com', $handler->failureMessage);
  }

  /**
   * Missing contact email is reported before attempting an API call.
   */
  public function testMissingEmailIsHandled(): void {
    $handler = $this->handler([]);
    $handler->data = [];
    $handler->deliver('completed', $this->createMock(WebformSubmissionInterface::class));
    self::assertSame(400, $handler->failure->getStatusCode());
  }

  /**
   * Missing keys still permit settings access and produce a controlled error.
   */
  public function testMissingKeyIsHandled(): void {
    $handler = $this->handler([], ['api_key' => '']);
    self::assertIsArray($handler->getSummary());
    $handler->deliver('completed', $this->createMock(WebformSubmissionInterface::class));
    self::assertSame(503, $handler->failure->getStatusCode());
  }

  /**
   * The migration hook preserves the existing plugin ID and handler options.
   */
  public function testLegacyDefinitionHandover(): void {
    require_once dirname(__DIR__, 3) . '/webform_brevo.module';
    $definitions = [
      'brevo' => ['class' => 'LegacyHandler', 'provider' => 'webform', 'id' => 'brevo', 'cardinality' => -1],
      'email' => ['class' => 'EmailHandler'],
    ];
    webform_brevo_webform_handler_info_alter($definitions);
    self::assertSame(WebformBrevoHandler::class, $definitions['brevo']['class']);
    self::assertSame('webform_brevo', $definitions['brevo']['provider']);
    self::assertSame('brevo', $definitions['brevo']['id']);
    self::assertSame(-1, $definitions['brevo']['cardinality']);
    self::assertSame(['class' => 'EmailHandler'], $definitions['email']);
  }

  /**
   * Only Webforms using the existing Brevo plugin are resaved on install.
   */
  public function testInstallationRefreshesAffectedFormsOnly(): void {
    require_once dirname(__DIR__, 3) . '/webform_brevo.install';
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $affected = $this->createMock(WebformInterface::class);
    $affected->method('get')->with('handlers')->willReturn([
      'contact_one' => ['id' => 'brevo', 'settings' => ['list_id' => 7]],
      'contact_two' => ['id' => 'brevo', 'settings' => ['list_id' => 8]],
    ]);
    $affected->expects(self::once())->method('save');
    $other = $this->createMock(WebformInterface::class);
    $other->method('get')->with('handlers')->willReturn(['email' => ['id' => 'email']]);
    $other->expects(self::never())->method('save');
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadMultiple')->willReturn([$affected, $other]);
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->method('getStorage')->with('webform')->willReturn($storage);
    $container = new ContainerBuilder();
    $container->set('entity_type.manager', $manager);
    \Drupal::setContainer($container);
    try {
      webform_brevo_install();
    }
    finally {
      if ($previous !== NULL) {
        \Drupal::setContainer($previous);
      }
      else {
        \Drupal::unsetContainer();
      }
    }
  }

  private function handler(array $responses, array $settings = [], ?array &$history = NULL, array $overrides = [], bool $module_override = FALSE): BrevoHandlerHarness {
    $stack = HandlerStack::create(new MockHandler($responses));
    if ($history !== NULL) {
      $stack->push(Middleware::history($history));
    }
    $messages = $this->createMock(WebformMessageManagerInterface::class);
    $messages->method('render')->willReturn('Provider synchronization failed.');
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('hasPermission')->willReturn(FALSE);
    $config = new ImmutableConfig('webform.webform.test_form', new MemoryStorage(), new EventDispatcher(), $this->createMock(TypedConfigManagerInterface::class));
    $config->initWithData([]);
    if ($module_override) {
      $config->setModuleOverride($overrides);
    }
    else {
      $config->setSettingsOverride($overrides);
    }
    $config_factory = $this->createMock(ConfigFactoryInterface::class);
    $config_factory->method('get')->with('webform.webform.test_form')->willReturn($config);
    $handler = new BrevoHandlerHarness(
      new BrevoContactClient(new Client(['handler' => $stack])),
      $messages,
      $account,
      $settings,
      $config_factory,
    );
    $webform = $this->createMock(WebformInterface::class);
    $webform->method('id')->willReturn('test_form');
    $handler->setWebform($webform);
    return $handler;
  }

}

/**
 * Isolates response handling from Webform rendering and token services.
 */
final class BrevoHandlerHarness extends WebformBrevoHandler {

  public array $data = ['email' => 'learner@example.com'];
  public ?ResponseInterface $failure = NULL;
  public string $failureMessage = '';
  public string $failureState = '';

  public function __construct(BrevoContactClient $client, WebformMessageManagerInterface $messages, AccountProxyInterface $account, array $settings, ConfigFactoryInterface $config_factory) {
    $this->configuration = $settings + [
      'api_key' => 'private-test-key', 'list_id' => 7,
      'completed_do' => TRUE, 'updated_do' => FALSE, 'deleted_do' => FALSE,
      'debug' => FALSE, 'completed_custom_data' => '', 'updated_custom_data' => '',
      'deleted_custom_data' => '', 'custom_data' => '', 'message' => '',
      'messages' => [], 'error_url' => '', 'excluded_data' => [], 'method' => 'POST',
    ];
    $this->contactClient = $client;
    $this->messageManager = $messages;
    $this->currentUser = $account;
    $this->handler_id = 'brevo';
    $this->pluginId = 'brevo';
    $this->pluginDefinition = ['label' => 'Brevo'];
    $this->configFactory = $config_factory;
  }

  public function deliver(string $state, WebformSubmissionInterface $submission): void {
    $this->manageContact($state, $submission);
  }

  protected function getRequestData($state, WebformSubmissionInterface $submission) {
    return $this->data;
  }

  protected function handleError($state, $message, $request_url, $request_method, $request_type, $request_options, $response) {
    $this->failure = $response;
    $this->failureMessage = $message;
    $this->failureState = $state;
  }

  protected function elementTokenValidate(array &$form, array $token_types = ['webform', 'webform_submission', 'webform_handler']) {
    // Token rendering is owned and tested by Webform.
  }

  protected function t($string, array $args = [], array $options = []) {
    return strtr($string, $args);
  }

}
