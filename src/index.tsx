import './styles.css';
import { definePterodactylExtension } from '@pterodactyl/sdk';
import Notice from './Notice';
import { useOpen } from './plans';
import { useCount } from './useCount';

export default definePterodactylExtension({
    setup({ screens, slots }) {
        screens.register('main', () => import('./Page'), {
            visible: ({ server }) => useOpen('scanner', server),
            badge: function useBadge({ server }) {
                const data = useCount(server?.attributes.uuid);
                const many = (data?.sure ?? 0) + (data?.likely ?? 0) + (data?.hint ?? 0);
                return many > 0 ? many : undefined;
            },
        });
        screens.register('owner', () => import('./owner/Page'));
        slots.register('server.console.before', Notice);
    },
});
