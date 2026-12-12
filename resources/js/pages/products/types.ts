export type Category = { id: number; name: string };

export type ProductValues = {
    name: string;
    description: string;
    category_id: string;
    price: string;
    currency: string | null;
};

export type CatalogProduct = {
    id: number;
    name: string;
    description: string | null;
    category_id: number | null;
    category: string | null;
    price: string | null;
    status: 'Unpublished' | 'Published' | 'Unpublished changes';
    draftRevision: string;
    published: {
        name: string;
        description?: string | null;
        category: string;
        price: string;
    } | null;
};
