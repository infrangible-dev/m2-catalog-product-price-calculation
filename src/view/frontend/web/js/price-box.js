/**
 * @author      Andreas Knollmann
 * @copyright   Copyright (c) 2014-2026 Softwareentwicklung Andreas Knollmann
 * @license     http://www.opensource.org/licenses/mit-license.php MIT
 */

define([
    'jquery',
    'Infrangible_CatalogProductPriceCalculation/js/model/calculation',
    'Infrangible_CatalogProductPriceCalculation/js/model/bundle-price',
    'Magento_Catalog/js/price-box'
], function ($, calculation, getBundlePrice) {
    'use strict';

    return $.widget('infrangible.priceBox', $.mage.priceBox, {
        options: {
            /**
             * The configuration of the price box, with the prices of the calculations by their codes.
             *
             * @type {?{calculatedPrices: Object, calculatedTierPrices: Object, tierPrices: Array}}
             */
            priceConfig: null
        },

        activeCalculationCode: null,
        activeCalculationCodes: null,
        bundlePrices: null,

        _init: function () {
            if (!this.options.priceConfig) {
                this.options.priceConfig = {};
            }

            if (!this.options.priceConfig.calculatedPrices) {
                this.options.priceConfig.calculatedPrices = {};
            }

            this.options.priceConfig.calculatedPrices['default'] = this.options.prices;

            calculation.getActiveCalculations().subscribe(function (activeCalculations) {
                this.activeCalculationCodes = activeCalculations.map(function (activeCalculation) {
                    return activeCalculation.code;
                });

                this.updatePrice();
                this.reloadPrice();
            }, this);

            this.options.priceTemplateInit = this.options.priceTemplate;
            this.options.priceTemplateCalculated = '<span class="price calculated"><%- data.formatted %></span>';

            this._super();
        },

        updatePrice: function (newPrices) {
            const selectedCalculationCode = this.updateCalculationPrices();

            if (this.activeCalculationCode !== selectedCalculationCode && selectedCalculationCode !== undefined) {
                // Magento only updates the prices that options change, for example not the price range of bundles
                this.cache.displayPrices = $.extend(true, {}, this.options.prices);
            }

            if (newPrices !== undefined || this.activeCalculationCode !== selectedCalculationCode) {
                this._super(newPrices);

                this.activeCalculationCode = selectedCalculationCode;
            }
        },

        updateProductTierPrice: function () {
            const selectedCalculationCode = this.updateCalculationPrices();

            this._super();

            this.activeCalculationCode = selectedCalculationCode;
        },

        /**
         * Shows the prices. The price of the selected products of a bundle product is calculated from the normal one.
         */
        reloadPrice: function () {
            const displayPrices = this.cache.displayPrices,
                normalPrices = this.options.priceConfig.calculatedPrices['default'],
                bundlePrices = this.bundlePrices;

            if (!bundlePrices || bundlePrices === normalPrices || !displayPrices) {
                this._super();

                return;
            }

            this.cache.displayPrices = $.extend(true, {}, displayPrices);

            [['finalPrice', 'minPrice', 'maxPrice'], ['basePrice', 'baseMinPrice', 'baseMaxPrice']].forEach(
                function (priceCodes) {
                    const price = this.cache.displayPrices[priceCodes[0]],
                        getRange = function (prices) {
                            return {min: prices[priceCodes[1]].amount, max: prices[priceCodes[2]].amount};
                        };

                    if (price) {
                        price.amount = getBundlePrice(price.amount, getRange(normalPrices), getRange(bundlePrices));
                    }
                },
                this
            );

            this._super();

            this.cache.displayPrices = displayPrices;
        },

        /**
         * Checks if the prices are the ones of a bundle product, which has a price range.
         *
         * @param {Object} calculatedPrices
         *
         * @return {Boolean}
         */
        isBundle: function (calculatedPrices) {
            const normalPrices = calculatedPrices['default'];

            return Boolean(normalPrices) && ['minPrice', 'baseMinPrice'].every(function (priceCode) {
                return normalPrices[priceCode];
            });
        },

        /**
         * Uses the prices of the active calculation with the highest priority that has prices of the product.
         */
        updateCalculationPrices: function () {
            if (!Array.isArray(this.activeCalculationCodes)) {
                return undefined;
            }

            if (this.activeCalculationCodes.length === 0) {
                this.options.priceTemplate = this.options.priceTemplateInit;

                return undefined;
            }

            this.options.priceTemplate = this.options.priceTemplateCalculated;

            const calculatedPrices = this.options.priceConfig.calculatedPrices || {},
                calculatedTierPrices = this.options.priceConfig.calculatedTierPrices,
                activeCalculationCode = this.activeCalculationCodes.find(function (code) {
                    return Object.prototype.hasOwnProperty.call(calculatedPrices, code);
                });

            if (activeCalculationCode === undefined) {
                return undefined;
            }

            if (this.isBundle(calculatedPrices)) {
                // the prices of the selected products are added to the normal prices, see reloadPrice()
                this.options.prices = $.extend({}, this.options.prices);
                this.bundlePrices = calculatedPrices[activeCalculationCode];

                ['minPrice', 'baseMinPrice', 'maxPrice', 'baseMaxPrice'].forEach(function (priceCode) {
                    this.options.prices[priceCode] = this.bundlePrices[priceCode];
                }, this);
            } else {
                this.options.prices = calculatedPrices[activeCalculationCode];
            }

            if (calculatedTierPrices) {
                this.options.priceConfig.tierPrices = calculatedTierPrices[activeCalculationCode];
            }

            return activeCalculationCode;
        }
    });
});
