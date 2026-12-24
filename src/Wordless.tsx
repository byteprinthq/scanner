import { Button, Spinner } from '@pterodactyl/sdk';
import { useWords } from './words';

/** Before the words are there. When they do not come at all, this is the only sentence that stands in the code. */
export const Wordless = () => {
    const { dead, again } = useWords();
    if (!dead) return <Spinner size='large' centered />;
    return (
        <div className='scanx-wordless' role='alert' lang='en' dir='ltr'>
            <p>The words of this page could not be loaded.</p>
            <Button onClick={again}>Try again</Button>
        </div>
    );
};
