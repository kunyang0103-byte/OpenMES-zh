import { usePage } from '@inertiajs/react';
import RoutingShell, { routesUrl, routingLayout } from './RoutingShell';
import RouteVersionEditor from './RouteVersionEditor';

export default function Design() {
    const props = usePage().props;
    const { engineer, product } = props;
    const url = routesUrl + '/' + product.id;
    const label = product.code + ' · ' + product.name + ' · ' + product.revision;

    return (
        <RoutingShell title={label} engineer={engineer} wide>
            <RouteVersionEditor key={product.id} props={props} url={url} showUrl={url} />
        </RoutingShell>
    );
}

Design.layout = routingLayout;
