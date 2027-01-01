/**
 * @author      Andreas Knollmann
 * @copyright   Copyright (c) 2014-2026 Softwareentwicklung Andreas Knollmann
 * @license     http://www.opensource.org/licenses/mit-license.php MIT
 */
define([], function () {
    'use strict';

    /**
     * Returns the prices of the variants of a configurable product with the active calculations.
     *
     * Each variant has the prices of the first active calculation with prices of it, because a calculation can belong
     * to a single variant. Variants without calculation keep the prices of Magento.
     *
     * @param {Object} calculatedOptionPrices the prices of the variants by calculation code
     * @param {Array<String>} codes the codes of the active calculations, the highest priority first
     *
     * @return {Object} the prices by variant ID
     */
    return function (calculatedOptionPrices, codes) {
        const defaultPrices = calculatedOptionPrices['default'] || {},
            optionPrices = {};

        Object.keys(defaultPrices).forEach(function (productId) {
            const code = codes.find(function (activeCode) {
                return calculatedOptionPrices[activeCode] && calculatedOptionPrices[activeCode][productId];
            });

            optionPrices[productId] = Object.assign(
                {},
                defaultPrices[productId],
                code ? calculatedOptionPrices[code][productId] : {}
            );
        });

        return optionPrices;
    };
});
