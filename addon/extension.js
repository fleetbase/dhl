/*
 * DHL Express in the console. Pallet draws the carrier from what its driver says on the server (the account form, the rates,
 * the booking, the tracking, and who pays duties when an order leaves the country), so this half has nothing of its own to
 * show yet. A choice that is only DHL's would be a component in the `ship` slot of this contribution.
 *
 * This file runs before the engine is loaded: it may only import what the console itself has.
 */
export default {
    setupExtension(app, universe) {
        const registryService = universe.getService('universe/registry-service');

        registryService?.register('pallet:carrier', 'contribution', 'dhl-express', {
            key: 'dhl-express',
            slots: {},
        });
    },
};
