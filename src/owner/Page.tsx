import { PageContentBlock, PageHeading } from '@pterodactyl/sdk';
import { Wordless } from '../Wordless';
import { useWords } from '../words';
import Harmless from './Harmless';
import History from './History';
import Rules from './Rules';
import Servers from './Servers';
import { useAddress } from '../step';

const tabs = { servers: Servers, rules: Rules, fine: Harmless, history: History };
type Tab = keyof typeof tabs;
const names = Object.keys(tabs) as Tab[];

export default function Page() {
    const { t, dir, speaks } = useWords();
    const [asked, setTab] = useAddress('tab');
    const tab = names.find((one) => one === asked) ?? 'servers';
    const Now = tabs[tab];
    if (!speaks) return <Wordless />;
    return (
        <PageContentBlock title={t('owner.title')}>
            <div className='scanx-page' dir={dir}>
                <PageHeading title={t('owner.title')} description={t('owner.about')} />
                <div role='tablist' aria-label={t('owner.title')} className='scanx-tabs'>
                    {names.map((one) => (
                        <button
                            key={one}
                            id={`scanx-tab-${one}`}
                            type='button'
                            role='tab'
                            aria-selected={tab === one}
                            aria-controls='scanx-panel'
                            tabIndex={tab === one ? 0 : -1}
                            onClick={() => setTab(one)}
                            onKeyDown={(event) => {
                                const step = { ArrowRight: 1, ArrowLeft: -1 }[event.key];
                                if (!step) return;
                                const next = names[(names.indexOf(tab) + (dir === 'rtl' ? -step : step) + names.length) % names.length] ?? tab;
                                setTab(next, true);
                                document.getElementById(`scanx-tab-${next}`)?.focus();
                            }}
                        >
                            {t(`owner.tabs.${one}`)}
                        </button>
                    ))}
                </div>
                <div id='scanx-panel' role='tabpanel' aria-labelledby={`scanx-tab-${tab}`} key={tab} className='scanx-panel'>
                    <Now />
                </div>
            </div>
        </PageContentBlock>
    );
}
