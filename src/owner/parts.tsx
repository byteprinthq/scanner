import { Button, Card, Dialog, Spinner } from '@pterodactyl/sdk';
import { useWords } from '../words';

/** Loading, or what went wrong with a way to try again. */
export function Wait({ error, again }: { error: unknown; again: () => unknown }) {
    const { t, problem } = useWords();
    if (!error) return <Spinner size='large' centered />;
    return (
        <Card className='scanx-none'>
            <p>{problem(error)}</p>
            <Button onClick={() => void again()}>{t('again')}</Button>
        </Card>
    );
}

export const Empty = ({ children }: { children: React.ReactNode }) => (
    <Card className='scanx-none'>
        <p>{children}</p>
    </Card>
);

export function Pages({ page, pages, go }: { page: number; pages: number; go: (page: number) => void }) {
    const { t, locale } = useWords();
    if (pages < 2) return null;
    const count = new Intl.NumberFormat(locale);
    return (
        <nav className='scanx-pages'>
            <Button.Text disabled={page <= 1} onClick={() => go(page - 1)}>{t('owner.before')}</Button.Text>
            <span className='scanx-help'>{t('owner.page', { page: count.format(page), pages: count.format(pages) })}</span>
            <Button.Text disabled={page >= pages} onClick={() => go(page + 1)}>{t('owner.after')}</Button.Text>
        </nav>
    );
}

/** Asks once more. */
export function Ask({ title, text, go, danger = false, pending, failure, onClose, onGo }: { title: string; text: string; go: string; danger?: boolean; pending: boolean; failure: unknown; onClose: () => void; onGo: () => void }) {
    const { t, dir, problem } = useWords();
    const Go = danger ? Button.Danger : Button;
    return (
        <Dialog open onClose={onClose} title={<span className='scanx-heading' dir={dir}>{title}</span>}>
            <div className='scanx-dialog' dir={dir}>
                <p>{text}</p>
                {!!failure && <p className='scanx-refused' role='alert'>{problem(failure)}</p>}
            </div>
            <Dialog.Footer>
                <div className='scanx-foot' dir={dir}>
                    <Button.Text onClick={onClose}>{t('cancel')}</Button.Text>
                    <Go disabled={pending} onClick={onGo}>{go}</Go>
                </div>
            </Dialog.Footer>
        </Dialog>
    );
}
