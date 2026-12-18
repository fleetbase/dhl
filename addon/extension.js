import { ExtensionComponent } from '@fleetbase/ember-core/contracts';

/*
 * DHL Express in the console. Pallet draws the carrier from what its driver says on the server (the account form, the rates,
 * the booking, the tracking), so this half only adds the few choices that are the carrier's own, above the rates when an
 * order ships. Without Pallet nothing is registered and nothing shows.
 *
 * This file runs before the engine is loaded: it may only import what the console itself has.
 */
export default {
    setupExtension(app, universe) {
        const registryService = universe.getService('universe/registry-service');

        registryService?.register('pallet:carrier', 'contribution', 'dhl-express', {
            key: 'dhl-express',
            slots: {
                ship: new ExtensionComponent('@fleetbase/dhl-engine', 'dhl-ship-options'),
            },
        });
    },
};
