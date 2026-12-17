import { SVGAttributes, useId } from 'react';

export default function AppLogoIcon(props: SVGAttributes<SVGElement>) {
    const gradientId = `stokity-gradient-${useId()}`;

    return (
        <svg {...props} viewBox="0 0 64 64" fill="none" xmlns="http://www.w3.org/2000/svg">
            <defs>
                <linearGradient id={gradientId} x1="6" y1="60" x2="58" y2="4" gradientUnits="userSpaceOnUse">
                    <stop offset="0" stopColor="#5B2A86" />
                    <stop offset="0.5" stopColor="#E2457E" />
                    <stop offset="1" stopColor="#F59A3B" />
                </linearGradient>
            </defs>
            <rect width="64" height="64" rx="14" fill={`url(#${gradientId})`} />
            <path
                d="M19.82 43.31 A9.6 9.6 0 1 0 29.00 30.90 A8.0 8.0 0 1 1 33.00 15.97 L34.91 14.06"
                fill="none"
                stroke="#fff"
                strokeWidth="6.8"
                strokeLinecap="round"
                strokeLinejoin="round"
            />
            <path d="M38.78 18.64 L40.07 8.90 L30.33 10.19 Z" fill="#fff" stroke="#fff" strokeWidth="1.6" strokeLinejoin="round" />
        </svg>
    );
}
