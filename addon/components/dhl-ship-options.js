import Component from '@glimmer/component';
import { action } from '@ember/object';

/**
 * DHL Express' own choices above the rates when an order ships across a customs border: who pays duties and taxes
 * (the incoterm) and why the goods leave the country. Left alone, the account's own choices are used.
 * What is set reaches the driver as `ShipmentRequest::$options`.
 */
export default class DhlShipOptionsComponent extends Component {
    incoterms = [
        { value: '', label: 'As the account says' },
        { value: 'DAP', label: 'DAP · the receiver pays' },
        { value: 'DDP', label: 'DDP · the sender pays' },
    ];

    reasons = [
        { value: '', label: 'As the account says' },
        { value: 'commercial_purpose_or_sale', label: 'Sale' },
        { value: 'gift', label: 'Gift' },
        { value: 'sample', label: 'Sample' },
        { value: 'return', label: 'Return' },
        { value: 'permanent', label: 'Permanent export' },
        { value: 'temporary', label: 'Temporary export' },
    ];

    get incoterm() {
        return this.args.with?.options?.incoterm ?? '';
    }

    get reason() {
        return this.args.with?.options?.export_reason ?? '';
    }

    /** Only an order that leaves the warehouse's country can need this; inside the EU the server leaves customs out. */
    get isAbroad() {
        const to = this.args.subject?.ship_to?.country;
        const from = this.args.subject?.warehouse?.country ?? this.args.subject?.warehouse_country;
        return !to || !from || String(to).toUpperCase() !== String(from).toUpperCase();
    }

    @action set(name, event) {
        this.args.with?.set?.(name, event.target.value || null);
    }
}
