/**
 * @author      Andreas Knollmann
 * @copyright   Copyright (c) 2014-2026 Softwareentwicklung Andreas Knollmann
 * @license     http://www.opensource.org/licenses/mit-license.php MIT
 */
define([], function () {
    'use strict';

    /**
     * Returns the calculated price of a bundle product for the normal price of the selected products.
     *
     * The price range shows how the calculation changes the price: a discount reduces both ends in proportion, a fixed
     * price makes them equal.
     *
     * @param {Number} price the normal price of the selected products
     * @param {{min: Number, max: Number}} normal the normal price range
     * @param {{min: Number, max: Number}} calculated the calculated price range
     *
     * @return {Number}
     */
    return function (price, normal, calculated) {
        if (normal.max > normal.min) {
            return calculated.min +
                (price - normal.min) * (calculated.max - calculated.min) / (normal.max - normal.min);
        }

        return normal.min > 0 ? price * calculated.min / normal.min : calculated.min;
    };
});
