<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Symfony\Component\Intl\Currencies;

/**
 * @property string|null $price
 * @property string|null $currency
 * @property array{name: string, description?: string|null, category: string, price: string, requires_preparation?: bool}|null $published
 */
#[Fillable(['name', 'description', 'category_id', 'price', 'currency', 'requires_preparation'])]
class Product extends Model
{
    protected $attributes = ['requires_preparation' => true];

    protected static function booted(): void
    {
        static::saving(function (Product $product) {
            $price = $product->getAttributes()['price'] ?? null;
            if ($price === null && $product->published === null) {
                $product->currency = null;
            } elseif ($product->currency === null || ($product->isDirty('price') && $price !== null && ! self::validPrice((string) $price, $product->currency))) {
                throw new LogicException('A price must use the confirmed restaurant currency and its precision.');
            }
        });
    }

    public static function validPrice(string $price, string $currency): bool
    {
        $digits = Currencies::getFractionDigits($currency);
        $fraction = $digits === 0 ? '' : '(?:\.\d{1,'.$digits.'})?';

        return preg_match('/^\d{1,10}'.$fraction.'$/D', $price) === 1;
    }

    /** @return Attribute<string|null, never> */
    protected function price(): Attribute
    {
        return Attribute::get(fn ($value) => $value === null ? null : $this->asDecimal($value, Currencies::getFractionDigits($this->currency)));
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    protected function casts(): array
    {
        return ['published' => 'array', 'requires_preparation' => 'boolean'];
    }

    public function draftRevision(): string
    {
        return hash('sha256', json_encode([$this->name, $this->description, $this->category_id, $this->currency, $this->price, $this->requires_preparation], JSON_THROW_ON_ERROR));
    }

    public function publicationStatus(): string
    {
        $published = $this->published;
        if ($published === null) {
            return 'Unpublished';
        }

        return $published['name'] === $this->name
            && ($published['description'] ?? null) === $this->description
            && $published['category'] === $this->category?->name
            && $published['price'] === $this->price
            && ($published['requires_preparation'] ?? true) === $this->requires_preparation
                ? 'Published'
                : 'Unpublished changes';
    }

    /** @return array<string, string> Reasons publication was rejected. */
    public function publish(string $reviewedDraft): array
    {
        return $this->getConnection()->transaction(function () use ($reviewedDraft) {
            $draft = self::query()->lockForUpdate()->findOrFail($this->id);
            if ($draft->draftRevision() !== $reviewedDraft) {
                return ['publication' => 'The draft changed. Review the latest values and publish again. This action did not update the menu.'];
            }

            return $draft->publishReviewedDraft();
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, string>
     */
    public function saveAndPublish(array $attributes, string $reviewedDraft): array
    {
        return $this->getConnection()->transaction(function () use ($attributes, $reviewedDraft) {
            $draft = self::query()->lockForUpdate()->findOrFail($this->id);
            if ($draft->draftRevision() !== $reviewedDraft) {
                return ['publication' => 'The draft changed. Review the latest values and publish again. This action did not save your edits or update the menu.'];
            }

            $draft->fill($attributes)->save();

            return $draft->publishReviewedDraft();
        }, 3);
    }

    /** @return array<string, string> */
    private function publishReviewedDraft(): array
    {
        $missing = [];
        if ($this->category === null) {
            $missing['category_id'] = 'Choose a category to publish.';
        }
        if ($this->price === null) {
            $missing['price'] = 'Enter a price to publish.';
        }
        if ($this->category === null || $this->price === null) {
            return $missing;
        }

        $this->published = ['name' => $this->name, 'description' => $this->description, 'category' => $this->category->name, 'price' => $this->price, 'requires_preparation' => $this->requires_preparation];
        $this->save();

        return [];
    }
}
