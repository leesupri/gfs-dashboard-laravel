<?php

namespace Tests\Feature;

use App\Mail\MenuCostAlertMail;
use App\Mail\MenuCostReminderMail;
use App\Models\MenuCostAlert;
use App\Models\MenuCostAlertItem;
use App\Services\MenuCost\MenuCostAlertService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Menu cost alert e-mail presentation: single-item detail card (2 × 2 figures), five-column batch
 * table, Indonesian Rupiah format, unverified costs never shown as verified, Outlook-safe markup.
 * Synthetic alerts only; mail is faked and nothing is sent.
 */
class MenuCostEmailLayoutTest extends TestCase
{
    use IsolatedReportDatabases;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00:00', 'Asia/Jakarta'));
        config(['app.url' => 'https://portal.example.com', 'mail.allow_private_links' => false]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /* ─────────────── synthetic data ─────────────── */

    private function item(array $over = []): array
    {
        $this->seq++;

        return $over + [
            'item_id' => 9000 + $this->seq, 'item_code' => 'T-' . $this->seq, 'item_name' => 'Test item ' . $this->seq,
            'department' => 'Kitchen', 'category' => 'Mains', 'price' => 58461.0, 'price_source' => 'price2', 'cost_source' => 'recipe',
            'cost' => 39130.0, 'cost_pct' => 66.9, 'margin' => 19331.0, 'cm_unit' => 19331.0, 'qty' => 12, 'net_sales' => 701532.0,
            'cm_total' => 231972.0, 'class' => 'plowhorse', 'severity' => 'high', 'complete' => true, 'reasons' => ['high_cost'],
            'thresholds' => ['warning' => 45, 'high' => 60], 'previous' => null, 'ingredients' => [],
        ];
    }

    private function alert(array $items, array $over = []): MenuCostAlert
    {
        $alert = MenuCostAlert::create($over + [
            'reference' => 'MCA-261209-' . str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
            'type' => count($items) === 1 ? 'single' : 'batch', 'source' => 'manual', 'severity' => 'high',
            'sender_name' => 'Synthetic Sender', 'subject' => '[GFS] Test alert', 'period_from' => '2026-11-09', 'period_to' => '2026-12-08',
            'calculated_at' => now(), 'price_level' => 2, 'cost_basis' => 'average', 'item_count' => count($items),
            'summary' => ['items' => count($items), 'critical' => 0, 'high' => 1, 'warning' => 0, 'data_issue' => 0, 'avg_cost_pct' => 66.9],
            'recipients' => [], 'notes' => 'Synthetic note', 'delivery_status' => 'draft', 'workflow_status' => 'open',
        ]);
        foreach ($items as $i) {
            MenuCostAlertItem::create($i + ['alert_id' => $alert->id]);
        }

        return $alert->fresh();
    }

    private function html(MenuCostAlert $alert): string
    {
        return (new MenuCostAlertMail($alert))->render();
    }

    private function text(string $html): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /* ─────────────── format ─────────────── */

    public function test_rupiah_format_is_indonesian(): void
    {
        $this->assertSame('Rp 39.130', MenuCostAlertService::rupiah(39130.4));
        $this->assertSame('Rp 58.461', MenuCostAlertService::rupiah(58461));
        $this->assertSame('-Rp 19.331', MenuCostAlertService::rupiah(-19331));
        $this->assertSame('Rp 0', MenuCostAlertService::rupiah(-0.2), 'no "-Rp 0"');
        $this->assertSame('Rp 12.500.000', MenuCostAlertService::rupiah(12500000));
        $this->assertSame('—', MenuCostAlertService::rupiah(null));
        $this->assertSame('Rp 3.000*', MenuCostAlertService::costRupiah(3000, false));
        $this->assertSame('Rp 12,50', MenuCostAlertService::costRupiah(12.5, true));
        $this->assertSame('n/a', MenuCostAlertService::costRupiah(0, false));
    }

    /* ─────────────── single item ─────────────── */

    public function test_single_item_has_a_detail_card_with_a_two_by_two_figure_block(): void
    {
        $html = $this->html($this->alert([$this->item(['item_name' => 'Beef rendang', 'item_code' => 'K-RENDANG', 'category' => 'Pasta & Rice'])]));
        $text = $this->text($html);

        $this->assertSame(4, substr_count($html, 'class="metric'), 'four labelled figures');
        foreach (['Selling price', 'Recipe cost', 'Cost %', 'Margin', 'Why this alert', 'Beef rendang', 'K-RENDANG · Pasta & Rice', 'High cost',
                  'Alert warning 45% · high 60%', 'Rp 58.461', 'Rp 39.130', '66,9%', 'Rp 19.331', 'Price 2', 'Verified recipe cost',
                  'Cost % at or above the high-cost threshold'] as $s) {
            $this->assertStringContainsString($s, $text, $s);
        }
        // Figures sit in their own labelled cells: the name is never between a figure label and its value.
        $this->assertMatchesRegularExpression('/Selling price\s*Rp 58\.461/u', $text);
        $this->assertMatchesRegularExpression('/Recipe cost\s*Rp 39\.130/u', $text);
        $this->assertMatchesRegularExpression('/Cost %\s*66,9%/u', $text);
        $this->assertMatchesRegularExpression('/Margin\s*Rp 19\.331/u', $text);
        $this->assertStringNotContainsString('Selling Price</th>', $html, 'no batch table for one item');
        // Details, summary and disclaimers are all still there.
        foreach (['Created', 'Sender', 'Reporting period', 'Recipe costing calculated', 'Price used', 'Synthetic note', 'Recommended actions',
                  'not the actual historical cost', 'Open Menu Engineering', 'Sign-in and the menu cost alert permission'] as $s) {
            $this->assertStringContainsString($s, $text, $s);
        }
        $this->assertSame(6, substr_count($html, '<td width="33%"'), 'severity summary kept');
    }

    public function test_critical_negative_margin_is_highlighted(): void
    {
        $html = $this->html($this->alert([$this->item([
            'price' => 39130, 'cost' => 58461, 'cost_pct' => 149.4, 'margin' => -19331, 'severity' => 'critical', 'reasons' => ['cost_above_price', 'negative_margin'],
        ])], ['severity' => 'critical']));
        $text = $this->text($html);

        $this->assertStringContainsString('-Rp 19.331', $text);
        $this->assertStringContainsString('149,4%', $text);
        $this->assertStringContainsString('Loss on every portion sold', $text);
        $this->assertStringContainsString('Recipe cost above selling price', $text);
        $this->assertMatchesRegularExpression('/class="metric s-loss"[^>]*color:#B42318;">-Rp 19\.331/', $html);
    }

    public function test_incomplete_recipe_is_never_shown_as_verified(): void
    {
        $html = $this->html($this->alert([$this->item([
            'cost_source' => 'recipe_incomplete', 'complete' => false, 'cost' => 10360, 'cost_pct' => null, 'margin' => null, 'cm_unit' => null,
            'severity' => 'data_issue', 'reasons' => ['incomplete_sub_recipe'], 'item_name' => 'Pizza',
            'ingredients' => [['name' => 'Pizza base', 'issues' => [[
                'type' => 'no_cost', 'label' => 'Ingredient has no cost', 'item_code' => 'R-OIL', 'item_name' => 'Olive oil',
                'path' => ['Pizza base (P-BASE)', 'Sauce (P-SAUCE)'], 'department' => 'Purchasing / Inventory (Store)',
            ]]]],
        ])], ['severity' => 'data_issue']));
        $text = $this->text($html);

        $this->assertStringContainsString('Rp 10.360*', $text);
        $this->assertStringContainsString('Cost (not verified)', $text);
        $this->assertStringContainsString('Recipe incomplete: partial cost, a lower bound', $text);
        $this->assertStringNotContainsString('Verified recipe cost', $text);
        $this->assertSame(2, substr_count($text, 'Not shown: cost not verified'), 'no cost % and no margin');
        $this->assertStringContainsString('Full cost cannot be verified (partial cost Rp 10.360 is a lower bound)', $text);
        $this->assertStringContainsString('Pizza › Pizza base (P-BASE) › Sauce (P-SAUCE): Olive oil (R-OIL) — Ingredient has no cost · suggested: Purchasing / Inventory (Store)', $text, 'nested evidence');
    }

    public function test_missing_recipe_shows_a_labelled_reference_cost(): void
    {
        $html = $this->html($this->alert([$this->item([
            'cost_source' => 'inventory_average', 'complete' => false, 'cost' => 3000, 'cost_pct' => null, 'margin' => null,
            'severity' => 'data_issue', 'reasons' => ['missing_recipe'],
        ])], ['severity' => 'data_issue']));
        $text = $this->text($html);

        $this->assertStringContainsString('Rp 3.000*', $text);
        $this->assertStringContainsString('avg cost · reference: no recipe, not verified', $text);
        $this->assertStringContainsString('(Rp 3.000 is a reference cost, not a recipe cost)', $text);
        $this->assertStringNotContainsString('Verified recipe cost', $text);
    }

    public function test_price1_fallback_is_marked(): void
    {
        $text = $this->text($this->html($this->alert([$this->item(['price_source' => 'price1_fallback', 'reasons' => ['price1_fallback']])])));
        $this->assertStringContainsString('Price 1 fallback: Price 2 missing', $text);
        $this->assertStringContainsString('Price 2 missing: Price 1 used', $text);
    }

    /* ─────────────── batch ─────────────── */

    public function test_batch_uses_a_five_column_table_with_the_item_details_in_the_item_column(): void
    {
        $long = 'Gundaling Farmstead Signature Slow-Roasted Wagyu Beef Rendang with Coconut Rice, Pickled Vegetables and Sambal Hijau';
        $html = $this->html($this->alert([
            $this->item(['item_name' => $long, 'item_code' => 'K-RENDANG']),
            $this->item(['item_name' => 'Wedding buffet platter', 'price' => 12500000, 'cost' => 6678000, 'cost_pct' => 53.4, 'margin' => 5822000, 'severity' => 'warning', 'reasons' => ['above_target']]),
            $this->item(['item_name' => 'Risotto', 'price' => 39130, 'cost' => 58461, 'cost_pct' => 149.4, 'margin' => -19331, 'severity' => 'critical', 'reasons' => ['cost_above_price', 'negative_margin']]),
            $this->item(['item_name' => 'Crème brûlée', 'cost_source' => 'recipe_incomplete', 'complete' => false, 'cost' => 10360, 'cost_pct' => null, 'margin' => null, 'severity' => 'data_issue', 'reasons' => ['missing_cost']]),
            $this->item(['item_name' => 'Milkshake', 'price_source' => 'price1_fallback', 'severity' => 'ok', 'reasons' => ['price1_fallback']]),
        ]));
        $text = $this->text($html);

        preg_match_all('/<th[^>]*>([^<]+)/', $html, $m);
        $this->assertSame(['Item', 'Selling Price', 'Recipe Cost', 'Cost %', 'Margin'], array_map('trim', $m[1]));
        $this->assertSame(0, substr_count($html, 'class="metric'), 'no single-item card');
        $this->assertStringContainsString(e($long), $html, 'long names kept whole (they wrap)');
        $this->assertStringContainsString('overflow-wrap:anywhere', $html);
        $this->assertStringContainsString('width:64px', $html, 'item column keeps a readable minimum without media queries');
        // Values follow their item, in header order.
        $this->assertMatchesRegularExpression('/Wedding buffet platter.*?Rp 12\.500\.000.*?Rp 6\.678\.000.*?53,4%.*?Rp 5\.822\.000/su', $text);
        $this->assertMatchesRegularExpression('/Risotto.*?Rp 39\.130.*?Rp 58\.461.*?149,4%.*?-Rp 19\.331.*?loss per portion/su', $text);
        $this->assertMatchesRegularExpression('/Crème brûlée.*?Rp 10\.360\*.*?recipe incomplete.*?—\s*not verified.*?—\s*not verified/su', $text);
        $this->assertStringContainsString('Price 1 fallback', $text);
        $this->assertMatchesRegularExpression('/class="s-loss"[^>]*color:#B42318;font-weight:bold;">-Rp 19\.331/', $html);
    }

    /* ─────────────── markup ─────────────── */

    public function test_markup_is_email_safe_and_mobile_ready(): void
    {
        $alert = $this->alert([$this->item(), $this->item()]);
        foreach ([$this->html($alert), $this->html($this->alert([$this->item()])), (new MenuCostReminderMail(collect([$alert])))->render()] as $html) {
            foreach (['display:flex', 'display:grid', '<script', 'blur(', 'animation', 'transition', '<img', 'http://'] as $bad) {
                $this->assertStringNotContainsString($bad, str_replace(['http://www.w3.org/1999/xhtml'], '', $html), $bad);
            }
            $this->assertStringContainsString('name="viewport"', $html);
            $this->assertStringContainsString('@media only screen and (max-width:480px)', $html);
            $this->assertStringContainsString('@media (prefers-color-scheme: dark)', $html);
            $this->assertStringContainsString('<!--[if mso]>', $html);
            $this->assertStringContainsString('role="presentation"', $html);
        }
        $html = $this->html($alert);
        $url = 'https://portal.example.com/reports/menu-cost-alerts/' . $alert->id;
        $this->assertStringContainsString('<v:roundrect', $html, 'Outlook button');
        $this->assertSame(2, substr_count($html, 'href="' . $url . '"'), 'VML and HTML buttons share the link');
    }

    public function test_reminder_uses_the_same_brand_and_public_links(): void
    {
        $alert = $this->alert([$this->item()], ['severity' => 'critical']);
        $html = (new MenuCostReminderMail(collect([$alert])))->render();

        $this->assertStringContainsString('href="https://portal.example.com/reports/menu-cost-alerts/' . $alert->id . '"', $html);
        $this->assertStringContainsString('href="https://portal.example.com/reports/menu-cost-alerts"', $html);
        $this->assertStringContainsString('#30553A', $html, 'forest green header');
        $this->assertStringContainsString('Critical', $html);
        $this->assertStringContainsString('not the actual historical cost', $html);
    }
}
