import { useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { owner } from '../api';
import { OldLook } from '../Page';
import { useWords } from '../words';
import { Empty, Pages, Wait } from './parts';

export default function History() {
    const { t } = useWords();
    const [page, setPage] = useState(1);
    const { data, error, refetch } = useQuery({ queryKey: ['scanner', 'owner', 'history', page], queryFn: () => owner.history(page), placeholderData: keepPreviousData });
    if (!data) return <Wait error={error} again={refetch} />;
    if (data.looks.length === 0) return <Empty>{t('history_none')}</Empty>;
    return (
        <div className='scanx-stack'>
            <ul className='scanx-list'>{data.looks.map((look) => <OldLook key={look.id} look={look} server={look.server ?? '?'} />)}</ul>
            <Pages page={data.page} pages={data.pages} go={setPage} />
        </div>
    );
}
