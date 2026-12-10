import { Image, type ImageSourcePropType } from 'react-native';
import logoDark from '../../assets/brand/logo-dark.png';
import logoSmallDark from '../../assets/brand/logo-small-dark.png';
import logoSmall from '../../assets/brand/logo-small.png';
import logo from '../../assets/brand/logo.png';
import { t } from '../i18n';
import { useTheme } from '../theme';

/**
 * The Techpos logo (ADR 0025 slice 5), from the back office's
 * techposlogo-transparent.png, cropped and resized to 1x, 2x and 3x copies
 * for the two places it shows: 112 dp wide on Unlock and 64 dp in More →
 * About. The dark copies turn the dark blue lettering light blue so it
 * reads on Sneat's dark page. Never stretched.
 */
const SOURCES: Readonly<
    Record<'large' | 'small', Record<'light' | 'dark', ImageSourcePropType>>
> = {
    large: { light: logo, dark: logoDark },
    small: { light: logoSmall, dark: logoSmallDark },
};

const WIDTH = { large: 112, small: 64 } as const;

/** Width over height of the cropped logo (355 × 138 px). */
export const LOGO_RATIO = 355 / 138;

export function TechposLogo({ size }: { size: 'large' | 'small' }) {
    const { scheme } = useTheme();
    const width = WIDTH[size];

    return (
        <Image
            source={SOURCES[size][scheme]}
            accessibilityRole="image"
            accessibilityLabel={t('brand.name')}
            resizeMode="contain"
            style={{ width, height: Math.round(width / LOGO_RATIO) }}
        />
    );
}
