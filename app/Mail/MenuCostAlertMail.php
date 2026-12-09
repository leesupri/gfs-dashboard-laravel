<?php

namespace App\Mail;

use App\Models\MenuCostAlert;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Menu Engineering cost alert (single, batch, digest or detection). Rendered from the stored
 * alert snapshot only: no Quinos query. Table-based HTML with inline styles for Outlook.
 */
class MenuCostAlertMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public MenuCostAlert $alert)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->alert->subject);
    }

    public function content(): Content
    {
        $items = $this->alert->items()->orderBy('id')->get();

        return new Content(
            view: 'emails.menu-cost-alert',
            with: [
                'alert'   => $this->alert,
                'items'   => $items,
                'actions' => self::recommendations($items->pluck('reasons')->flatten()->unique()->all()),
            ],
        );
    }

    /** Recommended actions for the reasons present in an alert. */
    public static function recommendations(array $reasons): array
    {
        $out = [];
        if (array_intersect($reasons, ['cost_above_price', 'negative_margin', 'newly_negative'])) {
            $out[] = 'Items with a negative margin lose money on every sale at the current recipe cost: review the selling price, the portion or the recipe first.';
        }
        if (array_intersect($reasons, ['high_cost', 'above_target', 'threshold_crossed'])) {
            $out[] = 'Check portion sizes, recipe quantities and supplier prices of the items at or above their alert thresholds, and consider a price review.';
        }
        if (array_intersect($reasons, ['cost_increase', 'margin_deterioration', 'price_decrease'])) {
            $out[] = 'For increased costs, check the ingredients listed as cost drivers for supplier price changes.';
        }
        if (array_intersect($reasons, ['missing_recipe', 'missing_cost', 'recipe_loop', 'no_price'])) {
            $out[] = 'Data issues: complete the recipe, ingredient costs, unit conversions or selling price in Quinos. These items cannot be assessed until then.';
        }
        if (in_array('price1_fallback', $reasons, true)) {
            $out[] = 'Set Price 2 in Quinos for items that fell back to Price 1.';
        }
        $out[] = 'Record what was checked and the outcome on the alert page (acknowledge, review, resolve or dismiss).';

        return $out;
    }
}
