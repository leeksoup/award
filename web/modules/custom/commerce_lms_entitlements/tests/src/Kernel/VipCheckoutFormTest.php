<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_lms_entitlements\Kernel;

use CommerceGuys\Intl\Currency\CurrencyRepository;
use CommerceGuys\Intl\Formatter\CurrencyFormatter;
use CommerceGuys\Intl\NumberFormat\NumberFormatRepository;
use Drupal\commerce_checkout\Plugin\Commerce\CheckoutFlow\CheckoutFlowInterface;
use Drupal\commerce_lms_entitlements\Entity\LmsOffer;
use Drupal\commerce_lms_entitlements\EntitlementManager;
use Drupal\commerce_lms_entitlements\Plugin\Commerce\CheckoutPane\VipUpgradePane;
use Drupal\commerce_lms_entitlements\SubscriptionCampaignResolver;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/** Exercises the checkbox with Drupal's actual form build/validation lifecycle. */
final class VipCheckoutFormTest extends KernelTestBase {

  protected static $modules = ['system'];

  private VipCheckoutTestForm $checkout;
  private array $data = [];
  private int $saves = 0;

  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->getDefinition('form_cache')->setPublic(TRUE);
  }

  protected function setUp(): void {
    parent::setUp();
    // These test doubles contain closures; test form processing without
    // serializing the synthetic host form into persistent form cache.
    $this->container->set('form_cache', $this->createMock(\Drupal\Core\Form\FormCacheInterface::class));
    $request = Request::create('/vip-checkout-test', 'POST');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $offer = new LmsOffer(['id' => 'monthly', 'variation_id' => 1, 'vip_enabled' => TRUE, 'vip_surcharge_number' => '12'], 'commerce_lms_offer');
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadByProperties')->willReturn([$offer]);
    $etm = $this->createMock(EntityTypeManagerInterface::class);
    $etm->method('getStorage')->with('commerce_lms_offer')->willReturn($storage);
    $manager = (new \ReflectionClass(EntitlementManager::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(EntitlementManager::class, 'entityTypeManager'))->setValue($manager, $etm);
    $item = $this->createMock(\Drupal\commerce_order\Entity\OrderItemInterface::class);
    $item->method('getQuantity')->willReturn('1');
    $item->method('getPurchasedEntityId')->willReturn('1');
    $order = $this->createMock(OrderInterface::class);
    $order->method('getItems')->willReturn([$item]);
    $order->method('hasField')->willReturn(FALSE);
    $order->method('getData')->willReturnCallback(fn ($key) => $this->data[$key] ?? NULL);
    $order->method('setData')->willReturnCallback(function ($key, $value) use ($order): OrderInterface {
      $this->data[$key] = $value;
      return $order;
    });
    $order->method('getState')->willReturn(new class {
      public function getId(): string { return 'draft'; }
    });
    $order->method('setRefreshState')->willReturnSelf();
    $order->method('save')->willReturnCallback(function (): int {
      $this->saves++;
      return 2;
    });
    $flow = $this->createMock(CheckoutFlowInterface::class);
    $flow->method('getOrder')->willReturn($order);
    $flow->method('getSteps')->willReturn(['order_information' => []]);
    $formatter = new CurrencyFormatter(new NumberFormatRepository(), new CurrencyRepository(), ['locale' => 'en-US']);
    $pane = new VipUpgradePane([], 'commerce_lms_vip_upgrade', ['default_step' => 'order_information', 'wrapper_element' => 'fieldset'], $flow, $etm, $manager, new SubscriptionCampaignResolver($etm), $formatter);
    $this->checkout = new VipCheckoutTestForm($pane);
  }

  public function testCheckboxRefreshIgnoresUnfinishedFieldsAndPreservesInput(): void {
    foreach ([1, 0] as $selected) {
      $state = $this->inputState([
        'vip' => ['selected' => $selected ? '1' : NULL],
        'learner' => '',
        'billing' => 'Unfinished billing entry',
        '_triggering_element_name' => 'vip[selected]',
      ]);
      $form = $this->container->get('form_builder')->buildForm($this->checkout, $state);
      self::assertSame([], $state->getErrors());
      self::assertTrue($state->isRebuilding());
      self::assertSame((bool) $selected, $this->data['commerce_lms_vip_selected']);
      self::assertSame('Unfinished billing entry', $form['billing']['#value']);
      self::assertSame($selected, (int) $form['vip']['selected']['#value']);
      self::assertSame(0, $this->checkout->submissions);
    }
    self::assertSame(2, $this->saves);
  }

  public function testContinueStillValidatesRequiredFields(): void {
    $state = $this->inputState(['vip' => ['selected' => 1], 'op' => 'Continue']);
    $this->container->get('form_builder')->buildForm($this->checkout, $state);
    self::assertArrayHasKey('learner', $state->getErrors());
    self::assertArrayHasKey('billing', $state->getErrors());
    self::assertSame(0, $this->saves);
    self::assertSame(0, $this->checkout->submissions);
  }

  public function testValidContinueSubmitsTheSelectedTier(): void {
    $state = $this->inputState([
      'vip' => ['selected' => '1'], 'op' => 'Continue',
      'learner' => 'learner@example.com', 'billing' => 'Completed billing entry',
    ]);
    $state->disableRedirect();
    $this->container->get('form_builder')->buildForm($this->checkout, $state);
    self::assertSame([], $state->getErrors());
    self::assertSame(1, $this->checkout->submissions);
    self::assertSame(1, $this->saves);
    self::assertTrue($this->data['commerce_lms_vip_selected']);
  }

  private function inputState(array $input): FormState {
    return (new FormState())->setUserInput(['form_id' => $this->checkout->getFormId()] + $input);
  }

}

/** Minimal checkout host for testing actual Form API processing. */
final class VipCheckoutTestForm extends FormBase {

  public int $submissions = 0;

  public function __construct(private VipUpgradePane $pane) {}

  public function getFormId(): string {
    return 'commerce_lms_vip_checkout_test';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#tree'] = TRUE;
    $form['#token'] = FALSE;
    $form['learner'] = ['#type' => 'email', '#title' => 'Learner', '#required' => TRUE];
    $form['billing'] = ['#type' => 'textfield', '#title' => 'Billing', '#required' => TRUE];
    $form['vip'] = $this->pane->buildPaneForm(['#parents' => ['vip']], $form_state, $form);
    $form['actions']['continue'] = ['#type' => 'submit', '#value' => 'Continue'];
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->submissions++;
    $this->pane->submitPaneForm($form['vip'], $form_state, $form);
  }

}
