import { normalizeName } from './helpers';

@Controller('/users')
export class UserService {
    @Get('/:id')
    async getUser(id: string): Promise<Response> {
        return fetch('/api/users/' + id);
    }

    saveUser(rawName: string): string {
        return normalizeName(rawName);
    }
}

export function bootstrap(): void {
    normalizeName('root');
}

