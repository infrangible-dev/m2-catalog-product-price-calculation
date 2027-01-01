<?php

declare(strict_types=1);

/**
 * @author      Andreas Knollmann
 * @copyright   Copyright (c) 2014-2026 Softwareentwicklung Andreas Knollmann
 * @license     http://www.opensource.org/licenses/mit-license.php MIT
 */

namespace Infrangible\CatalogProductPriceCalculation\Helper;

use Infrangible\CatalogProductPriceCalculation\Model\Calculation\Prices\SimpleFactory;
use Infrangible\CatalogProductPriceCalculation\Model\Calculation\PricesInterface;
use Infrangible\CatalogProductPriceCalculation\Model\CalculationDataInterface;
use Infrangible\CatalogProductPriceCalculation\Model\CalculationInterface;
use Infrangible\CatalogProductPriceCalculation\Model\Calculations;
use Infrangible\CatalogProductPriceCalculation\Model\CalculationsFactory;
use Magento\Bundle\Pricing\Price\FinalPrice as BundleFinalPrice;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Pricing\Price\FinalPrice;
use Magento\Directory\Model\PriceCurrency;
use Magento\Framework\DataObject;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Pricing\Adjustment\CalculatorInterface;
use Magento\Framework\Pricing\Amount\AmountFactory;
use Magento\Framework\Pricing\Amount\AmountInterface;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\Quote\Item\Option;

/**
 * Collects the calculations of other modules, calculates prices and sets the calculated prices of quote items.
 */
class Data
{
    /** Code of the quote item option with the calculation of the item. */
    public const QUOTE_ITEM_OPTION_CODE = 'price_calculation';

    /** @var Calculations|null */
    private ?Calculations $calculations = null;

    /**
     * @param CalculationsFactory $calculationsFactory
     * @param ManagerInterface $eventManager
     * @param SimpleFactory $pricesFactory
     * @param AmountFactory $amountFactory
     * @param CalculatorInterface $adjustmentCalculator
     * @param PriceCurrency $priceCurrency
     */
    public function __construct(
        protected CalculationsFactory $calculationsFactory,
        protected ManagerInterface $eventManager,
        protected SimpleFactory $pricesFactory,
        protected AmountFactory $amountFactory,
        protected CalculatorInterface $adjustmentCalculator,
        protected PriceCurrency $priceCurrency
    ) {
    }

    /**
     * Returns the calculations that the observers of the event "catalog_product_price_calculation" add.
     *
     * @return CalculationInterface[]
     */
    public function getCalculations(): array
    {
        if ($this->calculations === null) {
            $this->calculations = $this->calculationsFactory->create();

            $this->eventManager->dispatch(
                'catalog_product_price_calculation',
                ['calculations' => $this->calculations]
            );
        }

        return $this->calculations->getCalculations();
    }

    /**
     * Returns the calculations sorted by priority, the highest first.
     *
     * @param CalculationInterface[]|null $calculations the calculations of the event if null
     *
     * @return CalculationInterface[]
     */
    public function getSortedCalculations(?array $calculations = null): array
    {
        $calculations ??= $this->getCalculations();

        usort(
            $calculations,
            static fn(CalculationInterface $calculation1, CalculationInterface $calculation2): int =>
                $calculation2->getPriority() <=> $calculation1->getPriority()
        );

        return $calculations;
    }

    /**
     * Returns the calculated prices of the product as configuration of the price box.
     *
     * @param CalculationInterface $calculation
     * @param Product $product
     *
     * @return array
     * @phpstan-return array<string, array{amount: float, adjustments: array<string, mixed>}>
     * @throws LocalizedException
     */
    public function getProductCalculation(CalculationInterface $calculation, Product $product): array
    {
        $calculationPrices = $calculation->getProductPrices($product);

        $calculationData = [
            'basePrice'  => $this->getPriceConfig($calculationPrices->getFinalPrice()->getBaseAmount()),
            'finalPrice' => $this->getPriceConfig($calculationPrices->getFinalPrice()->getValue())
        ];

        $oldPrice = $calculationPrices->getOldPrice();

        if ($oldPrice !== null) {
            $calculationData[ 'baseOldPrice' ] = $this->getPriceConfig($oldPrice->getBaseAmount());
            $calculationData[ 'oldPrice' ] = $this->getPriceConfig($oldPrice->getValue());
        }

        $minimalPrice = $calculationPrices->getMinimalPrice();

        if ($minimalPrice !== null) {
            $calculationData[ 'baseMinPrice' ] = $this->getPriceConfig($minimalPrice->getBaseAmount());
            $calculationData[ 'minPrice' ] = $this->getPriceConfig($minimalPrice->getValue());
        }

        $maximalPrice = $calculationPrices->getMaximalPrice();

        if ($maximalPrice !== null) {
            $calculationData[ 'baseMaxPrice' ] = $this->getPriceConfig($maximalPrice->getBaseAmount());
            $calculationData[ 'maxPrice' ] = $this->getPriceConfig($maximalPrice->getValue());
        }

        return $calculationData;
    }

    /**
     * Returns a price of the configuration of the price box.
     *
     * @param float|null $amount
     *
     * @return array
     * @phpstan-return array{amount: float, adjustments: array<string, mixed>}
     */
    private function getPriceConfig(?float $amount): array
    {
        return ['amount' => (float)$amount, 'adjustments' => []];
    }

    /**
     * Returns the calculated tier prices of the product for quantities above 1.
     *
     * @param CalculationInterface $calculation
     * @param Product $product
     *
     * @return array
     * @phpstan-return array<int, array{qty: float, price: float, basePrice: float}>
     * @throws LocalizedException
     */
    public function getProductTierCalculation(CalculationInterface $calculation, Product $product): array
    {
        $tierPrices = [];

        foreach ($calculation->getProductTierPrices($product) as $calculationTierPrice) {
            if ($calculationTierPrice->getQty() > 1) {
                $tierPrices[] = [
                    'qty'       => $calculationTierPrice->getQty(),
                    'price'     => $calculationTierPrice->getFinalPrice()->getValue(),
                    'basePrice' => $calculationTierPrice->getFinalPrice()->getBaseAmount()
                ];
            }
        }

        return $tierPrices;
    }

    /**
     * Sets the calculated price of the calculation with the highest priority as custom price of the item.
     *
     * @param Item $item
     * @param Item[] $calculatedItems the items that already have a calculated price
     *
     * @return bool true if the item has a calculated price
     * @throws LocalizedException
     */
    public function updateItemPrice(Item $item, array $calculatedItems): bool
    {
        return $this->updateItemPriceWithCalculations($item, $calculatedItems, $this->getCalculations());
    }

    /**
     * Sets the calculated price of the calculation with the highest priority as custom price of the item.
     *
     * The calculation can be for the product or for the selected product of a configurable one. The price is always
     * the one of the selected product. If no calculation applies any more, the calculated price is removed.
     *
     * @param Item $item
     * @param Item[] $calculatedItems the items that already have a calculated price
     * @param CalculationInterface[] $calculations
     *
     * @return bool true if the item has a calculated price
     * @throws LocalizedException
     */
    public function updateItemPriceWithCalculations(Item $item, array $calculatedItems, array $calculations): bool
    {
        if ($item->isDeleted()) {
            return false;
        }

        $parentItem = $item->getParentItem();
        $selectedProduct = $this->getSelectedProduct($item);

        if ($parentItem instanceof Item) {
            if ($this->getSelectedProduct($parentItem) !== null) {
                // the item of the configurable product has the price
                $calculations = [];
            } elseif ($parentItem->getOptionByCode(self::QUOTE_ITEM_OPTION_CODE) !== null) {
                // the calculation of the bundle product already set the price
                return false;
            }
        }

        $product = $item->getProduct();

        foreach ($this->getSortedCalculations($calculations) as $calculation) {
            if ($this->hasCalculation($calculation, $product, $selectedProduct) &&
                $calculation->isAvailableForQuoteItem($item, $calculatedItems) &&
                $calculation->hasQuoteItemQty($item, $calculatedItems)) {

                if ($item->isChildrenCalculated() && $item->getChildren()) {
                    $this->setBundlePrices($item, $calculation);
                } else {
                    $prices = $calculation->getProductPrices($selectedProduct ?? $product);

                    $this->setItemCustomPriceValue(
                        $item,
                        ($this->getFixedBundlePrice($item, $calculation) ??
                            $prices->getCatalogPrice() ??
                            $prices->getFinalPrice()->getValue()) + $this->getOptionsPrice($item)
                    );
                }

                $item->addOption(
                    new DataObject(
                        [
                            'product' => $product,
                            'code'    => self::QUOTE_ITEM_OPTION_CODE,
                            'value'   => $calculation->getQuoteItemOptionCode()
                        ]
                    )
                );

                return true;
            }
        }

        if ($item->getOptionByCode(self::QUOTE_ITEM_OPTION_CODE) !== null) {
            $this->removeItemCustomPrice($item);

            if ($item->isChildrenCalculated()) {
                foreach ($item->getChildren() as $childItem) {
                    if ($childItem instanceof Item) {
                        $this->removeItemCustomPrice($childItem);
                    }
                }
            }

            $item->removeOption(self::QUOTE_ITEM_OPTION_CODE);
        }

        return false;
    }

    /**
     * Checks if the calculation is for the product, or for the selected product of a configurable product.
     *
     * @param CalculationInterface $calculation
     * @param Product $product
     * @param Product|null $selectedProduct
     *
     * @return bool
     */
    public function hasCalculation(
        CalculationInterface $calculation,
        Product $product,
        ?Product $selectedProduct
    ): bool {
        return $calculation->hasProductCalculation($product) ||
            ($selectedProduct !== null && $calculation->hasProductCalculation($selectedProduct));
    }

    /**
     * Returns the selected product of the item of a configurable product, or null for other items.
     *
     * @param Item $item
     *
     * @return Product|null
     */
    public function getSelectedProduct(Item $item): ?Product
    {
        $option = $item->getOptionByCode('simple_product');
        $product = $option instanceof Option ? $option->getProduct() : null;

        return $product instanceof Product ? $product : null;
    }

    /**
     * Returns the surcharge of the custom options of the item in the currency of the store.
     *
     * @param Item $item
     *
     * @return float
     */
    private function getOptionsPrice(Item $item): float
    {
        $product = $item->getProduct();

        if (! isset(((array)$product->getCustomOptions())[ 'option_ids' ])) {
            return 0.;
        }

        return $this->priceCurrency->roundPrice(
            $this->priceCurrency->convert((float)$product->getFinalPrice((float)$item->getQty())) -
                $this->getPriceWithoutOptions($item)
        );
    }

    /**
     * Returns the normal price of the item without its custom options in the currency of the store.
     *
     * @param Item $item
     *
     * @return float
     */
    private function getPriceWithoutOptions(Item $item): float
    {
        $product = clone $item->getProduct();

        $options = (array)$product->getCustomOptions();
        unset($options[ 'option_ids' ]);
        $product->setCustomOptions($options);

        return $this->priceCurrency->convert((float)$product->getFinalPrice((float)$item->getQty()));
    }

    /**
     * Returns the price of a bundle product with fixed price after the discount, or null for other items.
     *
     * The discount includes the surcharges of the selected products.
     *
     * @param Item $item
     * @param CalculationInterface $calculation
     *
     * @return float|null
     */
    private function getFixedBundlePrice(Item $item, CalculationInterface $calculation): ?float
    {
        if ($item->getProduct()->getTypeId() !== 'bundle' || ! $calculation instanceof CalculationDataInterface ||
            $calculation->getPrice() !== null) {
            return null;
        }

        return $this->priceCurrency->roundPrice(
            $this->getPriceWithoutOptions($item) * $this->getDiscountFactor($calculation->getDiscount() ?? 0)
        );
    }

    /**
     * Sets the calculated prices of the selected products of a bundle product with dynamic price.
     *
     * Magento adds the prices of the selected products and ignores a custom price of the bundle product itself. A fixed
     * price is divided among the selected products in proportion to their prices.
     *
     * @param Item $item
     * @param CalculationInterface $calculation
     *
     * @return void
     * @throws LocalizedException
     */
    private function setBundlePrices(Item $item, CalculationInterface $calculation): void
    {
        $product = $item->getProduct();
        $priceModel = $product->getPriceModel();

        $childItems = [];
        $childPrices = [];
        $total = 0.;

        foreach ($item->getChildren() as $childItem) {
            if ($childItem instanceof Item && ! $childItem->isDeleted()) {
                $childPrice = $this->priceCurrency->convert(
                    $priceModel->getChildFinalPrice(
                        $product,
                        $item->getQty(),
                        $childItem->getProduct(),
                        $childItem->getQty()
                    )
                );

                $childItems[] = $childItem;
                $childPrices[] = $childPrice;
                $total += $childPrice * (float)$childItem->getQty();
            }
        }

        $fixedPrice = $calculation instanceof CalculationDataInterface ? $calculation->getPrice() : null;
        $prices = $calculation->getProductPrices($product);

        if ($fixedPrice !== null) {
            $calculatedTotal = $prices->getCatalogPrice() ?? $prices->getFinalPrice()->getValue();
            $factor = $total > 0 ? $calculatedTotal / $total : 0.;
        } else {
            $oldPrice = $prices->getOldPrice()?->getValue() ?? 0.;
            $factor = $calculation instanceof CalculationDataInterface ?
                $this->getDiscountFactor($calculation->getDiscount() ?? 0) :
                ($oldPrice > 0 ? $prices->getFinalPrice()->getValue() / $oldPrice : 1.);
            $calculatedTotal = null;
        }

        $this->removeItemCustomPrice($item);

        $singleItem = null;
        $rest = $calculatedTotal ?? 0.;

        foreach ($childItems as $key => $childItem) {
            $childPrice = $this->priceCurrency->roundPrice($childPrices[ $key ] * $factor);
            $rest -= $childPrice * (float)$childItem->getQty();

            $this->setItemCustomPriceValue($childItem, $childPrice);

            if ((float)$childItem->getQty() === 1. && $childPrice > 0) {
                $singleItem = [$childItem, $childPrice];
            }
        }

        // rounding differences of a fixed price
        if ($calculatedTotal !== null && $singleItem !== null) {
            $this->setItemCustomPriceValue(
                $singleItem[ 0 ],
                max(0., $this->priceCurrency->roundPrice($singleItem[ 1 ] + $rest))
            );
        }
    }

    /**
     * Returns the part of the price that is left after the discount.
     *
     * @param int $discount in percent
     *
     * @return float
     */
    private function getDiscountFactor(int $discount): float
    {
        return (100 - max(0, min(100, $discount))) / 100;
    }

    /**
     * Sets the value of the price as custom price of the item.
     *
     * @param Item $item
     * @param AmountInterface $price
     *
     * @return void
     */
    public function setItemCustomPrice(Item $item, AmountInterface $price): void
    {
        $this->setItemCustomPriceValue($item, $price->getValue());
    }

    /**
     * Sets the price as custom price of the item.
     *
     * @param Item $item
     * @param float $price
     *
     * @return void
     */
    public function setItemCustomPriceValue(Item $item, float $price): void
    {
        $item->setData('custom_price', $price);
        $item->setData('original_custom_price', $price);
    }

    /**
     * Removes the custom price of the item.
     *
     * @param Item $item
     *
     * @return void
     */
    public function removeItemCustomPrice(Item $item): void
    {
        // the values are set to null, so that the save removes them (unsetData() would keep them)
        $item->setData('custom_price');
        $item->setData('original_custom_price');
        $item->setData('calculation_price');
        $item->setData('base_calculation_price');
    }

    /**
     * Calculates the prices of the product with a fixed price or a discount on its final price.
     *
     * The prices are amounts in the currency of the store with the adjustments of the display (for example the tax),
     * like the prices of Magento. A fixed price is in the base currency. For bundle products, the minimal and maximal
     * price are calculated as well.
     *
     * @param Product $product
     * @param CalculationDataInterface $calculationData
     *
     * @return PricesInterface
     * @throws LocalizedException if the calculation has neither a fixed price nor a discount
     */
    public function calculatePrices(Product $product, CalculationDataInterface $calculationData): PricesInterface
    {
        $fixedPrice = $calculationData->getPrice();
        $discount = $calculationData->getDiscount();

        if ($fixedPrice === null && $discount === null) {
            throw new LocalizedException(__('The price calculation has neither a fixed price nor a discount.'));
        }

        $finalPrice = $product->getPriceInfo()->getPrice(FinalPrice::PRICE_CODE);
        $finalAmount = $finalPrice->getAmount();

        $prices = $this->pricesFactory->create();

        $prices->setOldPrice($finalAmount);

        if ($fixedPrice !== null) {
            $catalogPrice = $this->priceCurrency->roundPrice($this->priceCurrency->convert($fixedPrice));
            $amount = $this->adjustmentCalculator->getAmount($catalogPrice, $product);

            $prices->setCatalogPrice($catalogPrice);
            $prices->setFinalPrice($amount);

            if ($finalPrice instanceof BundleFinalPrice) {
                $prices->setMinimalPrice($amount);
                $prices->setMaximalPrice($amount);
            }

            return $prices;
        }

        $factor = $this->getDiscountFactor($discount);

        $prices->setCatalogPrice($this->priceCurrency->roundPrice($finalPrice->getValue() * $factor));
        $prices->setFinalPrice($this->scaleAmount($finalAmount, $factor));

        if ($finalPrice instanceof BundleFinalPrice) {
            $prices->setMinimalPrice($this->scaleAmount($finalPrice->getMinimalPrice(), $factor));
            $prices->setMaximalPrice($this->scaleAmount($finalPrice->getMaximalPrice(), $factor));
        }

        return $prices;
    }

    /**
     * Returns the amount multiplied with the factor, with its adjustments.
     *
     * @param AmountInterface $amount
     * @param float $factor
     *
     * @return AmountInterface
     */
    public function scaleAmount(AmountInterface $amount, float $factor): AmountInterface
    {
        return $this->amountFactory->create(
            $this->priceCurrency->roundPrice($amount->getValue() * $factor),
            array_map(
                static fn(float $adjustmentAmount): float => $adjustmentAmount * $factor,
                $amount->getAdjustmentAmounts()
            )
        );
    }
}
