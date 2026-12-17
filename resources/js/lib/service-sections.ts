const order = ['Mesas', 'Pedidos', 'Preparación', 'Caja'] as const;
export type ServiceSection = (typeof order)[number];

export function visibleSections<T>(
    authorized: ServiceSection[],
    destinations: Partial<Record<ServiceSection, T>>,
) {
    return order.flatMap((name) => {
        const content = destinations[name];
        return content && authorized.includes(name) ? [{ name, content }] : [];
    });
}
