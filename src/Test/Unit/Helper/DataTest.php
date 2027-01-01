<?php

declare(strict_types=1);

/**
 * @author      Andreas Knollmann
 * @copyright   Copyright (c) 2014-2026 Softwareentwicklung Andreas Knollmann
 * @license     http://www.opensource.org/licenses/mit-license.php MIT
 */

namespace Infrangible\CatalogProductPriceCalculation\Test\Unit\Helper;

use Infrangible\CatalogProductPriceCalculation\Helper\Data;
use Infrangible\CatalogProductPriceCalculation\Model\Calculation\Prices\Simple;
use Infrangible\CatalogProductPriceCalculation\Model\Calculation\Prices\SimpleFactory;
use Infrangible\CatalogProductPriceCalculation\Model\CalculationDataInterface;
use Infrangible\CatalogProductPriceCalculation\Model\CalculationInterface;
use Infrangible\CatalogProductPriceCalculation\Model\CalculationsFactory;
use Magento\Bundle\Model\Product\Price as BundlePrice;
use Magento\Bundle\Pricing\Price\FinalPrice as BundleFinalPrice;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Pricing\Price\FinalPrice;
use Magento\Directory\Model\PriceCurrency;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Pricing\Adjustment\CalculatorInterface;
use Magento\Framework\Pricing\Amount\AmountFactory;
use Magento\Framework\Pricing\Amount\AmountInterface;
use Magento\Framework\Pricing\Amount\Base;
use Magento\Framework\Pricing\PriceInfo\Base as PriceInfo;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\Quote\Item\Option;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Tests the calculation of prices and the custom prices of quote items.
 */
#[AllowMockObjectsWithoutExpectations]
class DataTest extends TestCase
{
    /**
     * Tests a discount: the final price is reduced with its adjustments, the old price is the final price.
     *
     * @return void
     * @throws LocalizedException
     */
    public function testCalculatePricesWithDiscount(): void
    {
        $finalPrice = $this->createStub(FinalPrice::class);
        $finalPrice->method('getValue')->willReturn(100.);
        $finalPrice->method('getAmount')->willReturn(new Base(119., ['tax' => 19.]));

        $prices = $this->createHelper()->calculatePrices(
            $this->createProduct($finalPrice),
            $this->createCalculationData(null, 10)
        );

        $this->assertSame(107.1, $prices->getFinalPrice()->getValue());
        $this->assertEqualsWithDelta(17.1, $prices->getFinalPrice()->getAdjustmentAmount('tax'), 0.0001);
        $this->assertSame(90., $prices->getCatalogPrice());
        $this->assertSame(119., $prices->getOldPrice()?->getValue());
        $this->assertNull($prices->getMinimalPrice());
    }

    /**
     * Tests a fixed price: it is converted into the currency of the store and gets the adjustments of the display.
     *
     * @return void
     * @throws LocalizedException
     */
    public function testCalculatePricesWithFixedPrice(): void
    {
        $finalPrice = $this->createStub(FinalPrice::class);
        $finalPrice->method('getAmount')->willReturn(new Base(119., ['tax' => 19.]));

        $prices = $this->createHelper(2.)->calculatePrices(
            $this->createProduct($finalPrice),
            $this->createCalculationData(40., null)
        );

        $this->assertSame(80., $prices->getCatalogPrice());
        $this->assertSame(95.2, $prices->getFinalPrice()->getValue());
        $this->assertSame(80., $prices->getFinalPrice()->getBaseAmount());
    }

    /**
     * Tests the minimal and maximal price of bundle products.
     *
     * @return void
     * @throws LocalizedException
     */
    public function testCalculatePricesOfBundle(): void
    {
        $finalPrice = $this->createStub(BundleFinalPrice::class);
        $finalPrice->method('getValue')->willReturn(50.);
        $finalPrice->method('getAmount')->willReturn(new Base(50.));
        $finalPrice->method('getMinimalPrice')->willReturn(new Base(50.));
        $finalPrice->method('getMaximalPrice')->willReturn(new Base(80.));

        $helper = $this->createHelper();

        $prices = $helper->calculatePrices($this->createProduct($finalPrice), $this->createCalculationData(null, 50));

        $this->assertSame(25., $prices->getMinimalPrice()?->getValue());
        $this->assertSame(40., $prices->getMaximalPrice()?->getValue());

        $prices = $helper->calculatePrices($this->createProduct($finalPrice), $this->createCalculationData(30., null));

        $this->assertSame(35.7, $prices->getMinimalPrice()?->getValue());
        $this->assertSame(35.7, $prices->getMaximalPrice()?->getValue());
    }

    /**
     * Tests that a calculation without fixed price and discount is an error.
     *
     * @return void
     * @throws LocalizedException
     */
    public function testCalculatePricesWithoutData(): void
    {
        $this->expectException(LocalizedException::class);

        $this->createHelper()->calculatePrices(
            $this->createStub(Product::class),
            $this->createCalculationData(null, null)
        );
    }

    /**
     * Tests that the calculation with the highest priority sets the custom price and the option of the item.
     *
     * @return void
     * @throws LocalizedException
     */
    public function testUpdateItemPriceWithCalculations(): void
    {
        $prices = new Simple();
        $prices->setFinalPrice(new Base(9.52, ['tax' => 1.52]));
        $prices->setCatalogPrice(8.);

        $item = $this->createMock(Item::class);
        $item->method('getProduct')->willReturn($this->createStub(Product::class));
        $item->expects($this->exactly(2))->method('setData')->willReturnCallback(
            function (string $key, mixed $value) use ($item): Item {
                $this->assertContains($key, ['custom_price', 'original_custom_price']);
                $this->assertSame(8., $value);

                return $item;
            }
        );
        $item->expects($this->once())->method('addOption');

        $this->assertTrue(
            $this->createHelper()->updateItemPriceWithCalculations(
                $item,
                [],
                [
                    $this->createCalculation('low', 1, true, new Simple()),
                    $this->createCalculation('high', 5, true, $prices),
                    $this->createCalculation('none', 9, false, new Simple())
                ]
            )
        );
    }

    /**
     * Tests that the custom price and the option are removed if no calculation applies any more.
     *
     * @return void
     * @throws LocalizedException
     */
    public function testUpdateItemPriceRemovesCalculation(): void
    {
        $item = $this->createMock(Item::class);
        $item->method('getProduct')->willReturn($this->createStub(Product::class));
        $item->method('getOptionByCode')->willReturn($this->createStub(Option::class));
        $item->expects($this->once())->method('removeOption')->with(Data::QUOTE_ITEM_OPTION_CODE);
        $item->expects($this->exactly(4))->method('setData');

        $this->assertFalse(
            $this->createHelper()->updateItemPriceWithCalculations(
                $item,
                [],
                [$this->createCalculation('none', 1, false, new Simple())]
            )
        );
    }

    /**
     * Tests that the item of a configurable product gets the price of the selected product.
     *
     * @return void
     * @throws LocalizedException
     */
    public function testUpdateItemPriceUsesSelectedProduct(): void
    {
        $selectedProduct = $this->createStub(Product::class);

        $option = $this->createStub(Option::class);
        $option->method('getProduct')->willReturn($selectedProduct);

        $item = $this->createStub(Item::class);
        $item->method('getProduct')->willReturn($this->createStub(Product::class));
        $item->method('getOptionByCode')->willReturnCallback(
            static fn(string $code): ?Option => $code === 'simple_product' ? $option : null
        );

        $customPrices = [];
        $this->collectCustomPrices($item, $customPrices, 'item');

        $prices = new Simple();
        $prices->setFinalPrice(new Base(45.));

        // a calculation of the configurable product: the price is the one of the selected product
        $calculation = $this->createMock(CalculationInterface::class);
        $calculation->method('hasProductCalculation')->willReturnCallback(
            static fn(Product $product): bool => $product !== $selectedProduct
        );
        $calculation->method('isAvailableForQuoteItem')->willReturn(true);
        $calculation->method('hasQuoteItemQty')->willReturn(true);
        $calculation->expects($this->once())
            ->method('getProductPrices')
            ->with($this->identicalTo($selectedProduct))
            ->willReturn($prices);

        $this->assertTrue($this->createHelper()->updateItemPriceWithCalculations($item, [], [$calculation]));
        $this->assertSame(['item' => 45.], $customPrices);
    }

    /**
     * Tests that the surcharges of the custom options are added to the calculated price.
     *
     * @return void
     * @throws LocalizedException
     */
    public function testUpdateItemPriceAddsOptions(): void
    {
        $options = ['option_ids' => $this->createStub(Option::class)];

        $product = $this->createStub(Product::class);
        $product->method('getCustomOptions')->willReturn($options);
        $product->method('getFinalPrice')->willReturnOnConsecutiveCalls(40., 30.);

        $item = $this->createStub(Item::class);
        $item->method('getProduct')->willReturn($product);

        $customPrices = [];
        $this->collectCustomPrices($item, $customPrices, 'item');

        $prices = new Simple();
        $prices->setFinalPrice(new Base(20.));

        $this->assertTrue(
            $this->createHelper()->updateItemPriceWithCalculations(
                $item,
                [],
                [$this->createCalculation('fixed', 1, true, $prices)]
            )
        );
        $this->assertSame(['item' => 30.], $customPrices);
    }

    /**
     * Returns the calculation of a bundle product with the expected prices of its products.
     *
     * @return array
     * @phpstan-return array<string, array{float|null, int|null, array<string, float>}>
     */
    public static function getBundleCases(): array
    {
        return [
            'discount'                  => [null, 10, ['first' => 18., 'second' => 9.]],
            'fixed price'               => [25., null, ['first' => 12.5, 'second' => 6.25]],
            'fixed price with rounding' => [10.01, null, ['first' => 5.01, 'second' => 2.5]]
        ];
    }

    /**
     * Tests that the products of a bundle product with dynamic price get the calculated prices.
     *
     * @param float|null $price
     * @param int|null $discount
     * @param array $expected
     * @phpstan-param array<string, float> $expected
     *
     * @return void
     * @throws LocalizedException
     *
     * @dataProvider getBundleCases
     */
    #[DataProvider('getBundleCases')]
    public function testUpdateItemPriceOfBundle(?float $price, ?int $discount, array $expected): void
    {
        $priceModel = $this->createStub(BundlePrice::class);
        $priceModel->method('getChildFinalPrice')->willReturnOnConsecutiveCalls(20., 10.);

        $product = $this->createStub(Product::class);
        $product->method('getPriceModel')->willReturn($priceModel);

        $customPrices = [];
        $childItems = [];

        foreach (['first' => 1., 'second' => 2.] as $name => $qty) {
            $childItem = $this->createStub(Item::class);
            $childItem->method('getProduct')->willReturn($this->createStub(Product::class));
            $childItem->method('getQty')->willReturn($qty);
            $this->collectCustomPrices($childItem, $customPrices, $name);
            $childItems[] = $childItem;
        }

        $item = $this->createStub(Item::class);
        $item->method('getProduct')->willReturn($product);
        $item->method('isChildrenCalculated')->willReturn(true);
        $item->method('getChildren')->willReturn($childItems);

        $prices = new Simple();
        $prices->setFinalPrice(new Base($price ?? 36.));

        $calculation = $this->createStub(CalculationWithDataInterface::class);
        $calculation->method('hasProductCalculation')->willReturn(true);
        $calculation->method('isAvailableForQuoteItem')->willReturn(true);
        $calculation->method('hasQuoteItemQty')->willReturn(true);
        $calculation->method('getProductPrices')->willReturn($prices);
        $calculation->method('getPrice')->willReturn($price);
        $calculation->method('getDiscount')->willReturn($discount);

        $this->assertTrue($this->createHelper()->updateItemPriceWithCalculations($item, [], [$calculation]));
        $this->assertSame($expected, $customPrices);
    }

    /**
     * Tests that the discount of a bundle product with fixed price includes the surcharges of the selected products.
     *
     * @return void
     * @throws LocalizedException
     */
    public function testUpdateItemPriceOfBundleWithFixedPrice(): void
    {
        $product = $this->createStub(Product::class);
        $product->method('getTypeId')->willReturn('bundle');
        $product->method('getCustomOptions')->willReturn([]);
        $product->method('getFinalPrice')->willReturn(110.);

        $item = $this->createStub(Item::class);
        $item->method('getProduct')->willReturn($product);

        $customPrices = [];
        $this->collectCustomPrices($item, $customPrices, 'item');

        $prices = new Simple();
        $prices->setFinalPrice(new Base(90.));

        $calculation = $this->createStub(CalculationWithDataInterface::class);
        $calculation->method('hasProductCalculation')->willReturn(true);
        $calculation->method('isAvailableForQuoteItem')->willReturn(true);
        $calculation->method('hasQuoteItemQty')->willReturn(true);
        $calculation->method('getProductPrices')->willReturn($prices);
        $calculation->method('getDiscount')->willReturn(10);

        $this->assertTrue($this->createHelper()->updateItemPriceWithCalculations($item, [], [$calculation]));
        $this->assertSame(['item' => 99.], $customPrices);
    }

    /**
     * Collects the custom prices of the item.
     *
     * @param Item&Stub $item
     * @param array $customPrices
     * @param string $name
     * @phpstan-param array<string, mixed> $customPrices
     *
     * @return void
     */
    private function collectCustomPrices(Item&Stub $item, array &$customPrices, string $name): void
    {
        $item->method('setData')->willReturnCallback(
            static function (string $key, mixed $value = null) use ($item, &$customPrices, $name): Item {
                if ($key === 'custom_price') {
                    $customPrices[ $name ] = $value;
                }

                return $item;
            }
        );
    }

    /**
     * Returns a calculation.
     *
     * @param string $code
     * @param int $priority
     * @param bool $available
     * @param Simple $prices
     *
     * @return CalculationInterface
     */
    private function createCalculation(
        string $code,
        int $priority,
        bool $available,
        Simple $prices
    ): CalculationInterface {
        $calculation = $this->createStub(CalculationInterface::class);

        $calculation->method('getCode')->willReturn($code);
        $calculation->method('getPriority')->willReturn($priority);
        $calculation->method('hasProductCalculation')->willReturn($available);
        $calculation->method('isAvailableForQuoteItem')->willReturn(true);
        $calculation->method('hasQuoteItemQty')->willReturn(true);
        $calculation->method('getProductPrices')->willReturn($prices);
        $calculation->method('getQuoteItemOptionCode')->willReturn($code);

        return $calculation;
    }

    /**
     * Returns the data of a calculation.
     *
     * @param float|null $price
     * @param int|null $discount
     *
     * @return CalculationDataInterface
     */
    private function createCalculationData(?float $price, ?int $discount): CalculationDataInterface
    {
        $calculationData = $this->createStub(CalculationDataInterface::class);

        $calculationData->method('getPrice')->willReturn($price);
        $calculationData->method('getDiscount')->willReturn($discount);

        return $calculationData;
    }

    /**
     * Returns a product with the final price.
     *
     * @param FinalPrice $finalPrice
     *
     * @return Product
     */
    private function createProduct(FinalPrice $finalPrice): Product
    {
        $priceInfo = $this->createStub(PriceInfo::class);
        $priceInfo->method('getPrice')->willReturn($finalPrice);

        $product = $this->createStub(Product::class);
        $product->method('getPriceInfo')->willReturn($priceInfo);

        return $product;
    }

    /**
     * Returns the helper with a currency rate and a tax of 19 percent in the display.
     *
     * @param float $currencyRate
     *
     * @return Data
     */
    private function createHelper(float $currencyRate = 1.): Data
    {
        $pricesFactory = $this->createStub(SimpleFactory::class);
        $pricesFactory->method('create')->willReturnCallback(static fn(): Simple => new Simple());

        $amountFactory = $this->createStub(AmountFactory::class);
        $amountFactory->method('create')->willReturnCallback(
            static fn(float $amount, array $adjustmentAmounts = []): AmountInterface => new Base(
                $amount,
                $adjustmentAmounts
            )
        );

        $adjustmentCalculator = $this->createStub(CalculatorInterface::class);
        $adjustmentCalculator->method('getAmount')->willReturnCallback(
            static fn(float $amount): AmountInterface => new Base(round($amount * 1.19, 2), ['tax' => $amount * 0.19])
        );

        $priceCurrency = $this->createStub(PriceCurrency::class);
        $priceCurrency->method('convert')->willReturnCallback(
            static fn(float $amount): float => $amount * $currencyRate
        );
        $priceCurrency->method('roundPrice')->willReturnCallback(static fn(float $price): float => round($price, 2));

        return new Data(
            $this->createStub(CalculationsFactory::class),
            $this->createStub(ManagerInterface::class),
            $pricesFactory,
            $amountFactory,
            $adjustmentCalculator,
            $priceCurrency
        );
    }
}
