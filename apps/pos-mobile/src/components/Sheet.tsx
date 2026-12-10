import { X } from 'lucide-react-native';
import type { ReactNode } from 'react';
import { Modal, ScrollView, StyleSheet, View } from 'react-native';
import { t } from '../i18n';
import { spacing, useTheme } from '../theme';
import { Card, IconButton, Text } from '../ui';

/**
 * A dialog over the till (ADR 0025): a title, a scrolling body and buttons
 * that stay in view. A short fade, no slide, to stay light on a 3 GB
 * tablet. Up to 480 dp wide, so it reads the same on a phone and a tablet.
 */
export function Sheet({
    visible,
    title,
    onClose,
    children,
    footer,
}: {
    visible: boolean;
    title: string;
    onClose: () => void;
    children: ReactNode;
    footer?: ReactNode;
}) {
    const { c } = useTheme();

    return (
        <Modal
            visible={visible}
            transparent
            animationType="fade"
            onRequestClose={onClose}
        >
            <View style={styles.backdrop}>
                <Card style={styles.card}>
                    <View style={styles.header}>
                        <Text
                            variant="heading"
                            style={styles.title}
                            numberOfLines={2}
                        >
                            {title}
                        </Text>
                        <IconButton label={t('common.close')} onPress={onClose}>
                            <X color={c.foreground} size={22} />
                        </IconButton>
                    </View>
                    <ScrollView
                        style={styles.body}
                        contentContainerStyle={styles.content}
                        keyboardShouldPersistTaps="handled"
                    >
                        {children}
                    </ScrollView>
                    {footer !== undefined && (
                        <View style={styles.footer}>{footer}</View>
                    )}
                </Card>
            </View>
        </Modal>
    );
}

const styles = StyleSheet.create({
    backdrop: {
        flex: 1,
        backgroundColor: 'rgba(0, 0, 0, 0.4)',
        alignItems: 'center',
        justifyContent: 'center',
        padding: spacing.md,
    },
    card: { width: '100%', maxWidth: 480, maxHeight: '94%', gap: spacing.sm },
    header: { flexDirection: 'row', alignItems: 'center', gap: spacing.sm },
    title: { flex: 1 },
    body: { flexGrow: 0 },
    content: { gap: spacing.md, paddingBottom: spacing.sm },
    footer: { gap: spacing.sm },
});
