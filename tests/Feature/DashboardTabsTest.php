<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientPayment;
use App\Models\Order;
use App\Models\OrderProposal;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesRoles;
use Tests\TestCase;

class DashboardTabsTest extends TestCase
{
    use CreatesRoles;
    use RefreshDatabase;

    public function test_dashboard_defaults_to_orders_tab_and_keeps_its_filters_scoped(): void
    {
        $user = $this->analyticsUser();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Аналітика')
            ->assertSee('Заявки')
            ->assertSee('Замовлення')
            ->assertSeeInOrder(['value="orders"', 'value="proposals"'], false)
            ->assertSee('aria-selected="true"', false)
            ->assertSee('<input type="hidden" name="tab" value="orders">', false)
            ->assertSee(route('dashboard', ['tab' => 'orders']), false)
            ->assertSee('Кількість замовлень')
            ->assertViewIs('dashboard-orders')
            ->assertViewHas('activeTab', 'orders')
            ->assertViewHas('filters', fn (array $filters): bool => $filters['period'] === 'ytd');
    }

    public function test_both_dashboard_tabs_offer_and_calculate_the_new_period_presets(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-07 12:34:00', 'Europe/Kiev'));

        try {
            $user = $this->analyticsUser();
            $presetLabels = [
                'З початку поточного тижня',
                'З початку поточного місяця',
                'З початку поточного кварталу',
                'З початку поточного року',
                'За останні 90 днів',
                'За останні 180 днів',
                'За весь період',
                'Кастомний період',
            ];
            $expectedRanges = [
                'last_90_days' => ['2026-05-10', '2026-08-07'],
                'last_180_days' => ['2026-02-09', '2026-08-07'],
                'qtd' => ['2026-07-01', '2026-08-07'],
            ];

            foreach (['orders', 'proposals'] as $tab) {
                $expectedTitle = $tab === 'orders'
                    ? 'Аналітика — Замовлення'
                    : 'Аналітика — Заявки';

                $this->actingAs($user)
                    ->get(route('dashboard', ['tab' => $tab]))
                    ->assertOk()
                    ->assertSee('<title>'.$expectedTitle.'</title>', false)
                    ->assertSee('data-dashboard-period-block', false)
                    ->assertSee('data-auto-submit-period', false)
                    ->assertSee('data-auto-submit-custom-period', false)
                    ->assertSee('data-custom-period-error', false)
                    ->assertSee('class="grid grid-cols-2 gap-3"', false)
                    ->assertSeeInOrder($presetLabels)
                    ->assertViewHas('filters', fn (array $filters): bool => $filters['period'] === 'ytd');

                foreach ($expectedRanges as $period => [$from, $to]) {
                    $this->actingAs($user)
                        ->get(route('dashboard', ['tab' => $tab, 'period' => $period]))
                        ->assertOk()
                        ->assertViewHas('filters', fn (array $filters): bool => $filters['period'] === $period
                            && $filters['from'] === $from
                            && $filters['to'] === $to);
                }
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_incomplete_custom_period_is_blocked_in_browser_and_has_an_accurate_server_fallback(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-09 12:00:00', 'Europe/Kiev'));

        try {
            $user = $this->analyticsUser();

            foreach (['orders', 'proposals'] as $tab) {
                $this->actingAs($user)
                    ->get(route('dashboard', [
                        'tab' => $tab,
                        'period' => 'custom',
                        'from' => '2026-09-01',
                        'to' => '',
                    ]))
                    ->assertOk()
                    ->assertSee('Для кастомного періоду потрібно вказати обидві дати:', false)
                    ->assertSee('Кастомний період не застосовано. Показано дані з початку поточного року.', false)
                    ->assertViewHas('filters', fn (array $filters): bool => $filters['period'] === 'ytd'
                        && $filters['from'] === '2026-01-01'
                        && $filters['to'] === '2026-09-09');
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_analytics_page_can_be_opened_without_exposing_tabs_or_filters(): void
    {
        $user = $this->createUserWithRole(['can_analytics' => true]);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Аналітика')
            ->assertSee('Для вашої ролі не налаштовано доступних розділів аналітики.')
            ->assertDontSee('value="proposals"', false)
            ->assertDontSee('value="orders"', false)
            ->assertDontSee('Період')
            ->assertDontSee('Замовник');
    }

    public function test_orders_tab_is_independent_and_becomes_default_when_proposals_are_hidden(): void
    {
        $user = $this->createUserWithRole([
            'can_analytics' => true,
            'analytics_orders_show_kpi' => true,
            'analytics_orders_show_tables' => false,
            'analytics_orders_show_charts' => false,
            'analytics_orders_finance_access' => false,
        ]);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('value="orders"', false)
            ->assertDontSee('value="proposals"', false)
            ->assertSee('Кількість замовлень')
            ->assertViewHas('dashboardPermissions', fn (array $permissions): bool => $permissions['show_kpi'] === true
                && $permissions['show_tables'] === false
                && $permissions['show_finance'] === false);

        $this->actingAs($user)
            ->get(route('dashboard', ['tab' => 'proposals']))
            ->assertForbidden();
    }

    public function test_orders_tab_calculates_live_payment_statuses_without_rendering_proposals(): void
    {
        $user = $this->analyticsUser();
        $client = Client::factory()->create(['name' => 'Клієнт аналітики']);
        $otherClient = Client::factory()->create(['name' => 'Інший клієнт']);
        $orders = collect(range(0, 3))->map(fn (int $index): Order => Order::factory()->create([
            'client_id' => $index === 0 ? $otherClient->id : $client->id,
            'customer_name' => $index === 0 ? $otherClient->name : $client->name,
            'last_edited_by' => $user->id,
            'total_cost' => 1000,
            'amount_due' => 1000,
        ]));

        foreach ([1 => 200, 2 => 1000, 3 => 1200] as $orderIndex => $amount) {
            ClientPayment::query()->create([
                'client_id' => $client->id,
                'order_id' => $orders[$orderIndex]->id,
                'amount' => $amount,
                'amount_uah' => $amount,
                'currency' => 'UAH',
                'payment_type' => 'order',
                'paid_at' => now(),
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);
        }
        ClientPayment::query()->create([
            'client_id' => $client->id,
            'amount' => 1500,
            'amount_uah' => 1500,
            'currency' => 'UAH',
            'payment_type' => 'prepayment',
            'paid_at' => now(),
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);
        ClientPayment::query()->create([
            'client_id' => $client->id,
            'amount' => 300,
            'amount_uah' => 300,
            'currency' => 'UAH',
            'payment_type' => 'writeoff',
            'is_from_overpayment' => true,
            'paid_at' => now(),
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);

        $proposal = OrderProposal::factory()->forUser($user)->create([
            'proposal_number' => 'P-HIDDEN-IN-ORDERS',
        ]);

        $response = $this->actingAs($user)
            ->get(route('dashboard', ['tab' => 'orders', 'period' => 'all']));

        $response
            ->assertOk()
            ->assertSee('<input type="hidden" name="tab" value="orders">', false)
            ->assertSee('Кількість замовлень')
            ->assertSee('Вартість замовлень (грн)')
            ->assertSee('4 000.00')
            ->assertSee('2 400.00')
            ->assertSee('1 600.00')
            ->assertSee('Не сплачено')
            ->assertSee('Частково сплачено')
            ->assertSee('Сплачено')
            ->assertSee('Є переплата')
            ->assertSee('Клієнти-боржники')
            ->assertSee('Клієнти-інвестори')
            ->assertSee('Заборгованість клієнтів (грн)')
            ->assertSee('Поточна сума переплат (грн)')
            ->assertSee('Боржники за замовленнями')
            ->assertSee('Інвестори — поточні переплати')
            ->assertSee('Зведення за статусами оплати')
            ->assertSee('Зведення за статусами замовлень')
            ->assertSee('ordersAnalyticsModal')
            ->assertSee('data-period-sort="updated_at"', false)
            ->assertSee('data-period-sort="number"', false)
            ->assertSee('data-period-sort="payment_status"', false)
            ->assertSee('data-period-sort="customer"', false)
            ->assertSee('data-period-sort="user"', false)
            ->assertSee('data-period-sort="total_cost"', false)
            ->assertSee('data-period-sort="payments_total"', false)
            ->assertSee('data-period-sort="amount_due"', false)
            ->assertSee('href="'.route('orders.clients.show', $client).'"', false)
            ->assertSee('Замовлення у вибраному періоді')
            ->assertDontSee($proposal->proposal_number);
        $response
            ->assertViewHas('debtorClients', function ($debtors) use ($client): bool {
                $partialPaymentDebtor = $debtors->firstWhere('client_name', $client->name);

                return $debtors->count() === 2
                    && (float) $debtors->sum('debt_total') === 1800.0
                    && (int) ($partialPaymentDebtor['orders_count'] ?? 0) === 1
                    && (float) ($partialPaymentDebtor['payments_total'] ?? 0) === 200.0
                    && (float) ($partialPaymentDebtor['debt_total'] ?? 0) === 800.0;
            })
            ->assertViewHas('investorClients', fn ($investors): bool => $investors->count() === 1
                && (float) $investors->first()['overpayment_total'] === 1200.0)
            ->assertViewHas('kpi', fn (array $kpi): bool => $kpi['debtor_clients'] === 2
                && (float) $kpi['debt_total'] === 1800.0
                && $kpi['investor_clients'] === 1
                && (float) $kpi['investor_total'] === 1200.0);

        foreach ($orders as $order) {
            $response->assertSee($order->order_number);
        }
    }

    public function test_cancelled_orders_are_excluded_from_payment_status_analytics_debtors_and_period_list_while_merged_sources_are_excluded_from_order_status_summary(): void
    {
        $user = $this->analyticsUser();
        $client = Client::factory()->create(['name' => 'Клієнт скасованих замовлень']);
        $activeOrder = Order::factory()->create([
            'client_id' => $client->id,
            'customer_name' => $client->name,
            'last_edited_by' => $user->id,
            'status' => Order::STATUS_NEW,
            'total_cost' => 1000,
            'payments_total' => 0,
            'amount_due' => 1000,
        ]);
        $cancelledOrder = Order::factory()->create([
            'client_id' => $client->id,
            'customer_name' => $client->name,
            'last_edited_by' => $user->id,
            'status' => Order::STATUS_CANCELLED,
            'total_cost' => 500,
            'payments_total' => 0,
            'amount_due' => 500,
        ]);
        $mergedSourceOrder = Order::factory()->create([
            'client_id' => $client->id,
            'customer_name' => $client->name,
            'last_edited_by' => $user->id,
            'status' => Order::STATUS_CANCELLED,
            'items' => [],
            'total_cost' => 0,
            'payments_total' => 0,
            'amount_due' => 0,
        ]);

        $response = $this->actingAs($user)
            ->get(route('dashboard', ['tab' => 'orders', 'period' => 'all']))
            ->assertOk();

        $response
            ->assertViewHas('analyticsOrders', fn ($orders): bool => $orders->pluck('number')->all() === [$activeOrder->order_number])
            ->assertViewHas('debtorClients', fn ($debtors): bool => $debtors->count() === 1
                && (float) $debtors->first()['debt_total'] === 1000.0)
            ->assertViewHas('paymentStatusAnalyticsOrders', fn ($orders): bool => $orders->pluck('number')->all() === [$activeOrder->order_number])
            ->assertViewHas('statusStats', function (array $statuses): bool {
                $unpaid = collect($statuses)->firstWhere('key', 'unpaid');

                return (int) ($unpaid['count'] ?? 0) === 1
                    && (float) ($unpaid['total_cost'] ?? 0) === 1000.0
                    && (float) ($unpaid['amount_due'] ?? 0) === 1000.0;
            })
            ->assertViewHas('orderStatusAnalyticsOrders', fn ($orders): bool => $orders->pluck('number')->sort()->values()->all() === collect([
                $activeOrder->order_number,
                $cancelledOrder->order_number,
            ])->sort()->values()->all())
            ->assertViewHas('orderStatusStats', function (array $statuses): bool {
                $cancelled = collect($statuses)->firstWhere('key', Order::STATUS_CANCELLED);

                return (int) ($cancelled['count'] ?? 0) === 1
                    && (float) ($cancelled['total_cost'] ?? 0) === 500.0
                    && (float) ($cancelled['amount_due'] ?? 0) === 500.0;
            });

        $this->assertNotSame($cancelledOrder->order_number, $activeOrder->order_number);
        $this->assertNotSame($mergedSourceOrder->order_number, $activeOrder->order_number);
    }

    public function test_hidden_cancelled_orders_are_excluded_from_all_order_dashboard_analytics(): void
    {
        $user = $this->analyticsUser();
        $client = Client::factory()->create(['name' => 'Клієнт прихованого замовлення']);
        $visibleOrder = Order::factory()->create([
            'client_id' => $client->id,
            'customer_name' => $client->name,
            'created_by' => $user->id,
            'status' => Order::STATUS_NEW,
            'total_cost' => 1000,
        ]);
        $hiddenCancelledOrder = Order::factory()->create([
            'client_id' => $client->id,
            'customer_name' => $client->name,
            'created_by' => $user->id,
            'status' => Order::STATUS_CANCELLED,
            'total_cost' => 500,
            'hidden_at' => now(),
            'hidden_by' => $user->id,
        ]);

        $this->actingAs($user)
            ->get(route('dashboard', ['tab' => 'orders', 'period' => 'all']))
            ->assertOk()
            ->assertViewHas('analyticsOrders', fn ($orders): bool => $orders->pluck('number')->all() === [$visibleOrder->order_number])
            ->assertViewHas('paymentStatusAnalyticsOrders', fn ($orders): bool => $orders->pluck('number')->all() === [$visibleOrder->order_number])
            ->assertViewHas('orderStatusAnalyticsOrders', fn ($orders): bool => $orders->pluck('number')->all() === [$visibleOrder->order_number]);

        $this->assertNotNull(Order::withoutGlobalScopes()->findOrFail($hiddenCancelledOrder->id)->hidden_at);
    }

    public function test_orders_tables_show_top_ten_and_only_actual_clickable_statuses(): void
    {
        $user = $this->analyticsUser();

        foreach (range(1, 12) as $index) {
            $client = Client::factory()->create(['name' => 'Боржник '.$index]);
            Order::factory()->create([
                'client_id' => $client->id,
                'customer_name' => $client->name,
                'last_edited_by' => $user->id,
                'status' => Order::STATUS_NEW,
                'total_cost' => 1000 + $index,
                'amount_due' => 1000 + $index,
            ]);
        }

        $response = $this->actingAs($user)
            ->get(route('dashboard', ['tab' => 'orders', 'period' => 'all']))
            ->assertOk()
            ->assertSee('Боржники за замовленнями (ТОП 10)')
            ->assertSee('Інвестори — поточні переплати (ТОП 10)');

        $html = $response->getContent();
        $this->assertSame(10, substr_count($html, 'dashboard-top-debtor-row'));
        $this->assertSame(1, substr_count($html, 'data-analytics-popup="payment-status"'));
        $this->assertSame(1, substr_count($html, 'data-analytics-popup="order-status"'));
        $response->assertViewHas('debtorClients', fn ($rows): bool => $rows->count() === 12);
    }

    public function test_orders_tab_client_filter_does_not_reuse_proposal_tab_state(): void
    {
        $user = $this->analyticsUser();
        $firstClient = Client::factory()->create(['name' => 'Перший клієнт']);
        $secondClient = Client::factory()->create(['name' => 'Другий клієнт']);
        $firstOrder = Order::factory()->create([
            'client_id' => $firstClient->id,
            'customer_name' => $firstClient->name,
            'last_edited_by' => $user->id,
        ]);
        $secondOrder = Order::factory()->create([
            'client_id' => $secondClient->id,
            'customer_name' => $secondClient->name,
            'last_edited_by' => $user->id,
        ]);

        $this->actingAs($user)
            ->get(route('dashboard', [
                'tab' => 'orders',
                'period' => 'all',
                'client_id' => [$firstClient->id],
            ]))
            ->assertOk()
            ->assertSee($firstOrder->order_number)
            ->assertDontSee($secondOrder->order_number)
            ->assertSee(route('dashboard', ['tab' => 'orders']), false);

        $this->actingAs($user)
            ->get(route('dashboard', ['tab' => 'unsupported']))
            ->assertOk()
            ->assertSee('Кількість замовлень')
            ->assertDontSee('Кількість заявок');
    }

    public function test_orders_analytics_respects_own_order_scope_in_all_server_data(): void
    {
        $user = $this->createUserWithRole([
            'can_analytics' => true,
            'analytics_orders_show_kpi' => true,
            'analytics_orders_show_tables' => true,
            'analytics_orders_finance_access' => true,
            'can_orders' => true,
            'orders_proposals' => true,
            'orders_access' => true,
            'orders_scope' => 'own',
        ]);
        $otherUser = $this->createFullAccessUser();
        $ownClient = Client::factory()->create(['name' => 'Власний клієнт аналітики']);
        $foreignClient = Client::factory()->create(['name' => 'Чужий клієнт аналітики']);
        $ownOrder = Order::factory()->create([
            'client_id' => $ownClient->id,
            'customer_name' => $ownClient->name,
            'created_by' => $user->id,
            'last_edited_by' => $user->id,
            'total_cost' => 1111,
        ]);
        $foreignOrder = Order::factory()->create([
            'client_id' => $foreignClient->id,
            'customer_name' => $foreignClient->name,
            'created_by' => $otherUser->id,
            'last_edited_by' => $otherUser->id,
            'total_cost' => 9999,
        ]);

        $response = $this->actingAs($user)
            ->get(route('dashboard', ['tab' => 'orders', 'period' => 'all']))
            ->assertOk()
            ->assertSee($ownOrder->order_number)
            ->assertSee($ownClient->name)
            ->assertDontSee($foreignOrder->order_number)
            ->assertDontSee($foreignClient->name);

        $response
            ->assertViewHas('analyticsOrders', fn ($orders): bool => $orders->count() === 1)
            ->assertViewHas('clients', fn ($clients): bool => $clients->pluck('id')->all() === [$ownClient->id])
            ->assertViewHas('kpi', fn (array $kpi): bool => $kpi['order_count'] === 1 && (float) $kpi['total_cost'] === 1111.0);
    }

    public function test_orders_analytics_tab_and_its_content_require_a_separate_permission(): void
    {
        $user = $this->createUserWithRole([
            'can_analytics' => true,
            'analytics_show_kpi' => true,
            'analytics_show_charts' => true,
            'analytics_show_tables' => true,
            'analytics_finance_access' => true,
            'analytics_orders_show_kpi' => false,
            'analytics_orders_show_charts' => false,
            'analytics_orders_show_tables' => false,
            'analytics_orders_finance_access' => false,
        ]);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Заявки')
            ->assertDontSee('value="orders"', false);

        $this->actingAs($user)
            ->get(route('dashboard', ['tab' => 'orders']))
            ->assertForbidden();
    }

    public function test_payment_status_tiles_group_clients_by_full_order_cost_and_keep_existing_details(): void
    {
        $user = $this->analyticsUser();
        $firstClient = Client::factory()->create(['name' => 'Однакова назва']);
        $secondClient = Client::factory()->create(['name' => 'Однакова назва']);
        foreach ([[$firstClient, 100, 0], [$firstClient, 250, 0], [$secondClient, 400, 0], [$firstClient, 900, 100], [$firstClient, 500, 500], [$secondClient, 600, 700]] as [$client, $cost, $paid]) {
            $order = Order::factory()->create([
                'client_id' => $client->id, 'customer_name' => 'Застаріла назва',
                'created_by' => $user->id, 'status' => Order::STATUS_NEW,
                'total_cost' => $cost, 'payments_total' => 99999,
            ]);
            if ($paid > 0) {
                ClientPayment::query()->create([
                    'client_id' => $client->id, 'order_id' => $order->id,
                    'amount' => $paid, 'amount_uah' => $paid, 'currency' => 'UAH',
                    'payment_type' => 'order', 'paid_at' => now(),
                    'created_by' => $user->id, 'updated_by' => $user->id,
                ]);
            }
        }
        Order::factory()->create(['client_id' => $firstClient->id, 'status' => Order::STATUS_CANCELLED, 'total_cost' => 50000]);
        Order::factory()->create(['client_id' => $firstClient->id, 'hidden_at' => now(), 'total_cost' => 60000]);

        $response = $this->actingAs($user)->get(route('dashboard', ['tab' => 'orders', 'period' => 'all']))->assertOk();
        $groups = $response->viewData('paymentStatusClients');
        $this->assertSame(2, $groups['unpaid']->count());
        $this->assertSame($secondClient->public_id, $groups['unpaid'][0]['client_public_id']);
        $this->assertSame(400.0, $groups['unpaid'][0]['total_cost']);
        $this->assertSame(350.0, $groups['unpaid'][1]['total_cost']);
        $this->assertSame(2, $groups['unpaid'][1]['orders_count']);
        $this->assertSame('Однакова назва', $groups['unpaid'][1]['client_name']);
        $this->assertSame(900.0, $groups['partial'][0]['total_cost']);
        $this->assertSame(500.0, $groups['paid'][0]['total_cost']);
        $this->assertSame(600.0, $groups['overpaid'][0]['total_cost']);
        $this->assertSame(4, substr_count($response->getContent(), 'data-analytics-popup="payment-clients"'));
        $this->assertSame(4, substr_count($response->getContent(), 'data-analytics-popup="payment-status"'));

        $this->get(route('dashboard', ['tab' => 'orders', 'period' => 'all', 'client_id' => [$firstClient->id]]))
            ->assertOk()->assertViewHas('paymentStatusClients', fn ($rows): bool => $rows['unpaid']->count() === 1
                && $rows['unpaid'][0]['client_public_id'] === $firstClient->public_id
                && $rows['overpaid']->isEmpty());
    }

    public function test_payment_client_summary_respects_period_own_scope_and_has_no_hundred_order_limit(): void
    {
        $user = $this->createUserWithRole([
            'can_analytics' => true, 'analytics_orders_show_kpi' => true,
            'analytics_orders_show_tables' => true, 'analytics_orders_finance_access' => true,
            'can_orders' => true, 'orders_access' => true, 'orders_scope' => 'own',
        ]);
        $other = $this->createAdminUser();
        $client = Client::factory()->create();
        $updatedAt = now()->subDay();
        Order::factory()->count(101)->create([
            'client_id' => $client->id, 'created_by' => $user->id,
            'status' => Order::STATUS_NEW, 'total_cost' => 100, 'updated_at' => $updatedAt,
        ]);
        Order::factory()->create(['client_id' => $client->id, 'created_by' => $other->id, 'total_cost' => 99999, 'updated_at' => $updatedAt]);
        Order::factory()->create(['client_id' => $client->id, 'created_by' => $user->id, 'total_cost' => 88888, 'updated_at' => now()->subYear()]);
        $this->actingAs($user)->get(route('dashboard', [
            'tab' => 'orders', 'period' => 'custom',
            'from' => $updatedAt->copy()->subDay()->toDateString(), 'to' => now()->toDateString(),
        ]))->assertOk()->assertViewHas('paymentStatusClients', fn ($rows): bool => $rows['unpaid']->count() === 1
            && $rows['unpaid'][0]['orders_count'] === 101 && $rows['unpaid'][0]['total_cost'] === 10100.0);
    }

    public function test_payment_client_summary_does_not_expose_finance_or_bypass_table_permission(): void
    {
        $client = Client::factory()->create();
        $user = $this->createUserWithRole([
            'can_analytics' => true, 'analytics_orders_show_kpi' => true,
            'analytics_orders_show_tables' => true, 'analytics_orders_finance_access' => false,
        ]);
        Order::factory()->count(2)->create(['client_id' => $client->id, 'created_by' => $user->id, 'total_cost' => 123456, 'status' => Order::STATUS_NEW]);
        $this->actingAs($user)->get(route('dashboard', ['tab' => 'orders', 'period' => 'all']))->assertOk()
            ->assertViewHas('paymentStatusClients', fn ($rows): bool => $rows['unpaid'][0]['orders_count'] === 2
                && ! array_key_exists('total_cost', $rows['unpaid'][0]))
            ->assertDontSee('123456')
            ->assertDontSee('246912');
        $withoutTables = $this->createUserWithRole([
            'can_analytics' => true, 'analytics_orders_show_kpi' => true,
            'analytics_orders_show_tables' => false, 'analytics_orders_finance_access' => true,
        ]);
        $this->actingAs($withoutTables)->get(route('dashboard', ['tab' => 'orders', 'period' => 'all']))->assertOk()
            ->assertViewHas('paymentStatusClients', [])
            ->assertDontSee('data-analytics-popup="payment-clients"', false);
    }

    private function analyticsUser()
    {
        return $this->createUserWithRole([
            'can_analytics' => true,
            'analytics_show_kpi' => true,
            'analytics_show_charts' => true,
            'analytics_show_tables' => true,
            'analytics_finance_access' => true,
            'analytics_orders_show_kpi' => true,
            'analytics_orders_show_charts' => true,
            'analytics_orders_show_tables' => true,
            'analytics_orders_finance_access' => true,
            'can_orders' => true,
            'orders_proposals' => true,
            'orders_list_scope' => 'all',
            'orders_clients_manage' => true,
        ]);
    }
}
