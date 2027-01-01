/**
 * @author      Andreas Knollmann
 * @copyright   Copyright (c) 2014-2026 Softwareentwicklung Andreas Knollmann
 * @license     http://www.opensource.org/licenses/mit-license.php MIT
 */
define([
    'jquery',
    'Infrangible_CatalogProductPriceCalculation/js/model/calculation',
    'Infrangible_CatalogProductPriceCalculation/js/model/option-prices'
], function ($, calculation, getOptionPrices) {
    'use strict';

    /**
     * The configuration of the configurable product, with the prices of the calculations by their codes.
     *
     * @typedef {Object} ConfigurableConfig
     * @property {?Object} calculatedOptionPrices the prices of the variants by calculation code
     * @property {Object} optionPrices the prices of the variants that the price box shows
     */

    /**
     * Uses the calculated prices of the variants for the drop-down lists of a configurable product.
     */
    return function (widget) {
        $.widget('mage.configurable', widget, {
            /** @inheritdoc */
            _create: function () {
                this._super();

                calculation.getActiveCalculations().subscribe(this._updateCalculations, this);

                if (calculation.getActiveCalculations()().length > 0) {
                    this._updateCalculations(calculation.getActiveCalculations()());
                }
            },

            /**
             * Returns the configuration of the product.
             *
             * @returns {ConfigurableConfig}
             */
            _getCalculationConfig: function () {
                return this.options.spConfig;
            },

            /**
             * Uses the prices of the active calculations.
             *
             * @param {Array<{code: String}>} activeCalculations
             */
            _updateCalculations: function (activeCalculations) {
                const config = this._getCalculationConfig();

                if (!config.calculatedOptionPrices) {
                    return;
                }

                config.optionPrices = getOptionPrices(
                    config.calculatedOptionPrices,
                    activeCalculations.map(function (activeCalculation) {
                        return activeCalculation.code;
                    })
                );

                // the price box uses the active calculations first, the variants are relative to its prices
                setTimeout(this._reloadPrice.bind(this));
            }
        });

        return $.mage.configurable;
    };
});
