import type { SVGAttributes } from 'react';

export default function AppLogoIcon(props: SVGAttributes<SVGElement>) {
    return (
        <svg
            {...props}
            viewBox="0 0 32 32"
            fill="none"
            xmlns="http://www.w3.org/2000/svg"
        >
            <path
                d="M7.2 22.9 24.8 7.4c.8-.7 2 .1 1.6 1.1l-6.1 16.1c-.3.8-1.4.9-1.9.2l-3.1-4.5-6.6 4.3c-1.1.7-2.5-.8-1.5-1.7Z"
                fill="currentColor"
            />
            <path
                d="m15.4 20.3 4.8-4.9"
                stroke="white"
                strokeWidth="1.8"
                strokeLinecap="round"
            />
        </svg>
    );
}
