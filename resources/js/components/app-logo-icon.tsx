import { SVGAttributes } from 'react';

/** The Hub mark: a plain capital H. */
export default function AppLogoIcon(props: SVGAttributes<SVGElement>) {
    return (
        <svg {...props} viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
            <path d="M5.5 4h3.25v6.4h6.5V4h3.25v16h-3.25v-6.6h-6.5V20H5.5z" />
        </svg>
    );
}
