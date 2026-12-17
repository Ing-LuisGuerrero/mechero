import type { ComponentType } from 'react';

const order = ['Mesas', 'Pedidos', 'Preparación', 'Caja'] as const;
export type ServiceSection = (typeof order)[number];

export function visibleSections(
    authorized: ServiceSection[],
    destinations: Partial<Record<ServiceSection, ComponentType>>,
) {
    return order.flatMap((name) => {
        const Content = destinations[name];
        return Content && authorized.includes(name) ? [{ name, Content }] : [];
    });
}
