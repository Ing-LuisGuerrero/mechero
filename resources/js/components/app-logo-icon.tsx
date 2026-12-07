import type { SVGAttributes } from 'react';

export default function AppLogoIcon(props: SVGAttributes<SVGElement>) {
    return (
        <svg
            aria-hidden="true"
            viewBox="0 0 32 32"
            fill="currentColor"
            {...props}
        >
            <path d="M16 1C17 6 22 8 21 13Q24 11 24 8C30 17 26 22 19 23Q21 20 18 16Q18 19 15 21L14 23C7 22 5 17 8 12Q8 15 11 16C10 10 16 8 16 1Z" />
            <path d="M5.5 24.5h22q-1.5 5-7.5 5h-7q-6 0-7.5-5Z" />
        </svg>
    );
}
