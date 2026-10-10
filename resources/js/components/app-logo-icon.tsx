import type { SVGAttributes } from 'react';

/**
 * The Luncur mark: a browser window with a rocket launching out of it —
 * "dari file jadi website". Drawn in `currentColor` so it inherits the text
 * colour of whatever chip or button hosts it.
 */
export default function AppLogoIcon(props: SVGAttributes<SVGElement>) {
    return (
        <svg
            {...props}
            viewBox="0 0 32 32"
            fill="none"
            xmlns="http://www.w3.org/2000/svg"
        >
            <rect
                x="6.5"
                y="7"
                width="19"
                height="18"
                rx="3.5"
                fill="none"
                stroke="currentColor"
                strokeWidth="2"
            />
            <g fill="currentColor">
                <circle cx="10.2" cy="10.6" r="0.95" />
                <circle cx="13.2" cy="10.6" r="0.95" />
                <circle cx="16.2" cy="10.6" r="0.95" />
            </g>
            <g transform="translate(17.5 14.5) rotate(45) translate(-8 -9) scale(1.02)">
                <path
                    fillRule="evenodd"
                    fill="currentColor"
                    d="M8 .5C10.8 3 12 6.2 12 9.2V12.5H4V9.2C4 6.2 5.2 3 8 .5Zm0 3.5a2 2 0 1 0 0 4 2 2 0 0 0 0-4Z"
                />
                <path
                    fill="currentColor"
                    d="M4 10 .8 14 4 12.6Z M12 10 15.2 14 12 12.6Z"
                />
                <path fill="currentColor" d="M6 12.8 8 17.5 10 12.8Z" />
            </g>
        </svg>
    );
}
