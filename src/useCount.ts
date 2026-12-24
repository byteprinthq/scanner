import { useQuery } from '@tanstack/react-query';
import { api, type Count } from './api';
import { useSaid } from './plans';

/** How many finds are open, for the menu and the console page. Whoever may not see them gets no answer and sees nothing. */
export function useCount(server: string | undefined) {
    // Mostly the panel has said it with the server.
    const said = useSaid<Count>('scanner', server);
    const { data } = useQuery({ queryKey: ['scanner', server, 'count'], queryFn: () => api.count(server!), enabled: !!server && !said, staleTime: 60_000, retry: false });
    return said ?? data;
}
