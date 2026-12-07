import type { SVGAttributes } from 'react';

export default function AppLogoIcon(props: SVGAttributes<SVGElement>) {
    return (
        <svg
            aria-hidden="true"
            data-burner-mark=""
            viewBox="0 0 32 32"
            fill="currentColor"
            {...props}
        >
            <path
                data-burner-flame=""
                d="M16 1C17 6 22 8 21 13Q24 11 24 8C30 17 26 22 19 23Q21 20 18 16Q18 19 15 21L14 23C7 22 5 17 8 12Q8 15 11 16C10 10 16 8 16 1Z"
            />
            <path
                className="burner-core"
                opacity="0"
                fill="#ffd387"
                d="M13 19C12 15 17 14 16 9C21 13 18 15 21 14C22 18 19 20 17 21Q18 18 16 17Q16 20 13 19Z"
            />
            <path d="M5.5 24.5h22q-1.5 5-7.5 5h-7q-6 0-7.5-5Z" />
            <ellipse
                className="burner-ember"
                opacity="0"
                cx="13"
                cy="10"
                rx="1.35"
                ry="2"
            />
            <circle
                className="burner-ember"
                opacity="0"
                cx="21"
                cy="12"
                r="1.45"
            />
        </svg>
    );
}
