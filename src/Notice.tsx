import { Alert, PanelLink, useCurrentServerRequired, useServerPermission } from '@pterodactyl/sdk';
import { useOpen } from './plans';
import { useCount } from './useCount';
import { useWords } from './words';

/** Above the console, only when there is something to look at. */
export default function Notice() {
    const { uuid, identifier } = useCurrentServerRequired().attributes;
    const may = useServerPermission('ext.scanner.view');
    const open = useOpen('scanner', uuid);
    const data = useCount(may && open ? uuid : undefined);
    // The words are asked for when there is something to say, not on every page.
    return data && data.sure + data.likely > 0 ? <Said sure={data.sure > 0} identifier={identifier} /> : null;
}

function Said({ sure, identifier }: { sure: boolean; identifier: string }) {
    const { t, dir, speaks } = useWords();
    if (!speaks) return null;
    return (
        <Alert type={sure ? 'danger' : 'warning'} className='scanx-notice'>
            <div className='scanx-notice-line' dir={dir}>
                <span>{t(sure ? 'notice_sure' : 'notice')}</span>
                <PanelLink className='scanx-link' destination={{ extension: 'scanner', screen: 'main', params: { id: identifier } }}>
                    {t('look')}
                </PanelLink>
            </div>
        </Alert>
    );
}
