import React, { useEffect, useState } from 'react';
import {
    Box,
    Typography,
    Switch,
    FormGroup,
    FormControlLabel,
    MenuItem,
    Select,
    FormControl,
    Chip,
    Tooltip,
} from '@mui/material';
import HelpOutlineIcon from '@mui/icons-material/HelpOutline';
import { useAdminTheme } from '../../../src/shared/adminTheme/AdminThemeProvider';
import { COMPONENTS } from '../../../src/shared/adminTheme/tokens';
import SettingsSectionCard from '../../../src/pages/Settings/components/SettingsSectionCard';
import {
    LEGACY_MULTI_SELECT_SX,
    LEGACY_SELECT_MENU_PROPS,
} from '../../../src/pages/Settings/components/LegacyMuiSelect';

const fieldLabelSx = (colors) => ({
    fontSize: 14,
    fontWeight: 500,
    color: colors.textPrimary,
    mb: '8px',
    lineHeight: '20px',
});

const infotipSlotProps = {
    popper: { sx: { zIndex: 100000 } },
    tooltip: {
        sx: {
            bgcolor: '#fff',
            color: '#374151',
            fontSize: 12,
            fontWeight: 400,
            lineHeight: 1.45,
            p: '8px 10px',
            borderRadius: '8px',
            border: '1px solid #E8E4F4',
            boxShadow: '0 8px 24px rgba(61, 46, 124, 0.12)',
            maxWidth: 240,
        },
    },
    arrow: {
        sx: {
            color: '#fff',
            '&::before': {
                border: '1px solid #E8E4F4',
                boxSizing: 'border-box',
            },
        },
    },
};

function SettingsInfotip({ title }) {
    return (
        <Tooltip title={title} placement="bottom-start" arrow slotProps={infotipSlotProps}>
            <HelpOutlineIcon
                sx={{
                    fontSize: 16,
                    color: '#8B7EC8',
                    cursor: 'help',
                    flexShrink: 0,
                }}
            />
        </Tooltip>
    );
}

const switchSx = (colors) => ({
    width: 32,
    height: 16,
    padding: 0,
    '& .MuiSwitch-switchBase': {
        padding: '2px',
        '&.Mui-checked': {
            transform: 'translateX(16px)',
            color: colors.white,
            '& + .MuiSwitch-track': {
                backgroundColor: colors.configure,
                opacity: 1,
            },
        },
    },
    '& .MuiSwitch-thumb': {
        width: 12,
        height: 12,
        boxShadow: '0 1px 3px rgba(16,24,40,0.1)',
    },
    '& .MuiSwitch-track': {
        borderRadius: 9,
        backgroundColor: colors.toggleOff || colors.switchTrackOff,
        opacity: 1,
    },
});

export default function RewardSettingsView({ data }) {
    const { colors } = useAdminTheme();
    const [selectedStatuses, setSelectedStatuses] = useState(
        Array.isArray(data.reward_setting?.status) ? data.reward_setting.status : []
    );

    useEffect(() => {
        setSelectedStatuses(
            Array.isArray(data.reward_setting?.status) ? data.reward_setting.status : []
        );
    }, [data.reward_setting?.status]);

    const handleStatusChange = (event) => {
        const { target: { value } } = event;
        setSelectedStatuses(
            typeof value === 'string' ? value.split(',') : value,
        );
    };

    const handleStatusDelete = (statusToRemove) => {
        setSelectedStatuses((prev) => prev.filter((status) => status !== statusToRemove));
    };

    return (
        <Box
            sx={{
                width: '100%',
                display: 'flex',
                flexDirection: 'column',
                gap: '24px',
            }}
        >
            <Box sx={{ width: '100%', display: 'flex', flexDirection: 'column' }}>
                <Box sx={{ display: 'inline-flex', alignItems: 'center', gap: '4px', mb: 1.5 }}>
                    <Typography sx={{ ...COMPONENTS.sectionLabel, mb: 0 }}>
                        Single Product Reward
                    </Typography>
                    <SettingsInfotip title="Enable this option if you want to give a reward for single product." />
                </Box>
                <SettingsSectionCard colors={colors} variant="nested">
                    <FormGroup>
                        {data.point_types.map((pt) => {
                            const isEnabled = data.reward_setting?.types?.[pt.id] == 1 || data.reward_setting?.types?.[pt.id] == 'yes';
                            return (
                                <Box key={pt.id} sx={{ mb: 0.5 }}>
                                    <input type="hidden" name={pt.name} value="0" />
                                    <FormControlLabel
                                        sx={{
                                            ml: 0,
                                            mr: 0,
                                            gap: '12px',
                                            '& .MuiFormControlLabel-label': { fontSize: 14, fontWeight: 400 },
                                        }}
                                        control={
                                            <Switch
                                                defaultChecked={isEnabled}
                                                name={pt.name}
                                                value="1"
                                                sx={switchSx(colors)}
                                            />
                                        }
                                        label={
                                            <Typography sx={{ color: colors.textPrimary, fontSize: 14, fontWeight: 400, lineHeight: '18px' }}>
                                                {pt.label}
                                            </Typography>
                                        }
                                    />
                                </Box>
                            );
                        })}
                    </FormGroup>
                </SettingsSectionCard>
            </Box>

            <Box sx={{ width: '100%', display: 'flex', flexDirection: 'column' }}>
                <Box sx={{ display: 'inline-flex', alignItems: 'center', gap: '4px', mb: 1.5 }}>
                    <Typography sx={{ ...COMPONENTS.sectionLabel, mb: 0 }}>
                        Reward On Order Statuses
                    </Typography>
                    <SettingsInfotip title="Select the order status on which you want to give points." />
                </Box>
                <SettingsSectionCard colors={colors} variant="nested">
                    <Typography sx={fieldLabelSx(colors)}>Status</Typography>
                    <FormControl fullWidth size="small">
                        <Select
                            multiple
                            displayEmpty
                            value={selectedStatuses}
                            onChange={handleStatusChange}
                            MenuProps={LEGACY_SELECT_MENU_PROPS}
                            renderValue={(selected) => {
                                if (!selected.length) {
                                    return (
                                        <Typography sx={{ color: colors.textSecondary, fontSize: 14 }}>
                                            Select statuses
                                        </Typography>
                                    );
                                }
                                return (
                                    <Box sx={{ display: 'flex', flexWrap: 'wrap', gap: 0.5 }}>
                                        {selected.map((value) => {
                                            const statusObj = data.order_statuses.find((s) => s.id === value);
                                            return (
                                                <Chip
                                                    key={value}
                                                    label={statusObj ? statusObj.label : value}
                                                    size="small"
                                                    onDelete={() => handleStatusDelete(value)}
                                                    onMouseDown={(event) => {
                                                        event.stopPropagation();
                                                    }}
                                                    sx={{
                                                        height: 24,
                                                        fontSize: 12,
                                                        bgcolor: colors.sidebarActive || '#f3edff',
                                                        color: colors.textPrimary,
                                                        '& .MuiChip-deleteIcon': {
                                                            fontSize: 16,
                                                            color: colors.textSecondary,
                                                            '&:hover': {
                                                                color: colors.textPrimary,
                                                            },
                                                        },
                                                    }}
                                                />
                                            );
                                        })}
                                    </Box>
                                );
                            }}
                            sx={LEGACY_MULTI_SELECT_SX}
                        >
                            {data.order_statuses.map((status) => (
                                <MenuItem key={status.id} value={status.id}>
                                    {status.label}
                                </MenuItem>
                            ))}
                        </Select>
                    </FormControl>

                    {selectedStatuses.map((statusValue) => (
                        <input
                            key={statusValue}
                            type="hidden"
                            name={data.status_field_name}
                            value={statusValue}
                        />
                    ))}
                    {selectedStatuses.length === 0 && (
                        <input type="hidden" name={data.status_field_name} value="" />
                    )}
                </SettingsSectionCard>
            </Box>
        </Box>
    );
}
