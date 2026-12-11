export type User = {
    id: number;
    name: string;
    usuario: string;
    avatar?: string;
    [key: string]: unknown;
};

export type Auth = {
    user: User;
};
