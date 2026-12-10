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
 * The Techpos logo (ADR 0025 slices 5 and 6), from the back office's
 * techposlogo-transparent.png and favicon, at 1x, 2x and 3x:
 * - launch: the mark centred above the two centred lines of the wordmark,
 *   160 dp wide, on the boot screen and at the top of Unlock (as the
 *   native splash shows it);
 * - large: the wordmark beside the mark, 112 dp wide;
 * - small: the same, 64 dp wide, in More → About.
 * The dark copies turn the dark blue lettering light blue. Never stretched.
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
    launch: { width: 160, ratio: 160 / 183 },
    large: { width: 112, ratio: 355 / 138 },
    small: { width: 64, ratio: 355 / 138 },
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

export function TechposLogo({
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
