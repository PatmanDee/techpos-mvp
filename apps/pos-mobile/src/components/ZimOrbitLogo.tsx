import type { Scheme } from '@pos/tokens';
import { Image, type ImageSourcePropType } from 'react-native';
import launchDark from '../../assets/brand/launch-dark.png';
import launch from '../../assets/brand/launch.png';
import logoDark from '../../assets/brand/logo-dark.png';
import logoSmallDark from '../../assets/brand/logo-small-dark.png';
import logoSmall from '../../assets/brand/logo-small.png';
import logo from '../../assets/brand/logo.png';
import { t } from '../i18n';
import { useTheme } from '../theme';

/**
 * The ZimOrbit logo (ADR 0025 slices 5 and 6), from the back office's
 * public/logo masters, at 1x, 2x and 3x:
 * - launch: the planet centred above the wordmark, 160 dp wide, on the boot
 *   screen and at the top of Unlock (as the native splash shows it);
 * - large: the planet beside the wordmark, 200 dp wide, over the PIN pad;
 * - small: the same, 128 dp wide, in More → About.
 * The designer supplies a light and a dark master. Never stretched.
 */
export type LogoVariant = 'launch' | 'large' | 'small';

const SOURCES: Readonly<
    Record<LogoVariant, Record<Scheme, ImageSourcePropType>>
> = {
    launch: { light: launch, dark: launchDark },
    large: { light: logo, dark: logoDark },
    small: { light: logoSmall, dark: logoSmallDark },
};

/** Width in dp and width over height of each artwork. */
const SIZE: Readonly<Record<LogoVariant, { width: number; ratio: number }>> = {
    launch: { width: 160, ratio: 1116 / 588 },
    large: { width: 200, ratio: 1680 / 325 },
    small: { width: 128, ratio: 1680 / 325 },
};

/** For places outside the theme, such as the boot screen. */
export function BrandImage({
    variant,
    scheme,
    width = SIZE[variant].width,
}: {
    variant: LogoVariant;
    scheme: Scheme;
    width?: number;
}) {
    return (
        <Image
            source={SOURCES[variant][scheme]}
            accessibilityRole="image"
            accessibilityLabel={t('brand.name')}
            resizeMode="contain"
            style={{ width, height: Math.round(width / SIZE[variant].ratio) }}
        />
    );
}

export function ZimOrbitLogo({
    size,
    width,
}: {
    size: LogoVariant;
    /** Smaller than the artwork's own width, never larger. */
    width?: number;
}) {
    const { scheme } = useTheme();

    return (
        <BrandImage
            variant={size}
            scheme={scheme}
            width={
                width === undefined
                    ? undefined
                    : Math.min(width, SIZE[size].width)
            }
        />
    );
}
