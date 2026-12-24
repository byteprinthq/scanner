import { Button, http, toast } from '@pterodactyl/sdk';
import { useMutation, useQuery } from '@tanstack/react-query';
import { admin, owner } from '../api';
import { usePlace } from '../Finds';
import { exactly, useWords } from '../words';
import { Empty, Wait } from './parts';

export default function Harmless() {
    const { t, locale, problem } = useWords();
    const place = usePlace();
    const { data, error, refetch } = useQuery({ queryKey: ['scanner', 'owner', 'fine'], queryFn: owner.fine });
    const drop = useMutation({
        mutationFn: (id: number) => http.delete(`${admin}/fine/${id}`),
        onSuccess: () => (toast.success(t('not_fine_done')), void refetch()),
        onError: (failure) => toast.error(problem(failure)),
    });
    if (!data) return <Wait error={error} again={refetch} />;
    if (data.length === 0) return <Empty>{t('owner.fine_none')}</Empty>;
    return (
        <div className='scanx-stack'>
            <p className='scanx-about'>{t('owner.fine_about')}</p>
            <ul className='scanx-list'>
                {data.map((one) => (
                    <li key={one.id} className='scanx-row'>
                        <div>
                            <p className='scanx-name'>{t(`rules.${one.rule}.name`)}</p>
                            <bdi className='scanx-path'>{place(one)}</bdi>
                            <p className='scanx-help scanx-facts'>
                                <bdi>{one.server ?? t('fine_everywhere')}</bdi>
                                <bdi>{exactly(one.at, locale)}</bdi>
                                {one.by && <span>{t('fine_by', { name: one.by })}</span>}
                            </p>
                        </div>
                        <Button.Text disabled={drop.isPending} onClick={() => drop.mutate(one.id)}>{t('not_fine')}</Button.Text>
                    </li>
                ))}
            </ul>
        </div>
    );
}
