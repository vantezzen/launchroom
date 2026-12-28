import { hasLogo } from '@/components/logo';
import type { ImageReference } from './image-reference';

/** The image's own mark when there is one (nginx, postgres, ghost…), else Docker's. */
export function imageLogo(reference: ImageReference | null): string {
    const name = reference?.repository.split('/').pop() ?? '';

    return name !== '' && hasLogo(name) ? name : 'docker';
}
