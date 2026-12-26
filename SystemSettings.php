<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML;

use Piwik\Piwik;
use Piwik\Settings\FieldConfig;
use Piwik\Settings\Plugin\SystemSetting;
use Piwik\Validators\UrlLike;

class SystemSettings extends \Piwik\Settings\Plugin\SystemSettings
{
    public const MATCH_EMAIL = 'email';
    public const MATCH_LOGIN = 'login';
    public const MATCH_NONE = 'none';
    public const PASSWORD_ALL = 'all';
    public const PASSWORD_UNLINKED = 'unlinked';
    public const PASSWORD_NONE = 'none';

    public SystemSetting $idpEntityId;
    public SystemSetting $idpSsoUrl;
    public SystemSetting $idpCertificate;
    public SystemSetting $idpMetadataUrl;
    public SystemSetting $emailAttribute;
    public SystemSetting $loginAttribute;
    public SystemSetting $groupsAttribute;
    public SystemSetting $createAccounts;
    public SystemSetting $matchBy;
    public SystemSetting $defaultSites;
    public SystemSetting $bindToBrowser;
    public SystemSetting $idpSloUrl;
    public SystemSetting $passwordLogin;
    public SystemSetting $breakGlass;
    public SystemSetting $confirmWithoutPassword;

    protected function init(): void
    {
        $this->idpEntityId = $this->text('idpEntityId', FieldConfig::UI_CONTROL_TEXT);
        $this->idpSsoUrl = $this->text('idpSsoUrl', FieldConfig::UI_CONTROL_URL, function (FieldConfig $field) {
            $field->validators[] = new UrlLike();
        });
        $this->idpCertificate = $this->text('idpCertificate', FieldConfig::UI_CONTROL_TEXTAREA, function (FieldConfig $field) {
            $field->validate = function ($value) {
                if ($value !== '' && !Sso::certificates($value)) {
                    throw new \Exception(Piwik::translate('RebelSAML_ExceptionCertificateNotReadable'));
                }
            };
        });
        $this->idpMetadataUrl = $this->text('idpMetadataUrl', FieldConfig::UI_CONTROL_URL);
        $this->emailAttribute = $this->text('emailAttribute', FieldConfig::UI_CONTROL_TEXT);
        $this->loginAttribute = $this->text('loginAttribute', FieldConfig::UI_CONTROL_TEXT);
        $this->groupsAttribute = $this->text('groupsAttribute', FieldConfig::UI_CONTROL_TEXT);
        $this->createAccounts = $this->checkbox('createAccounts', true);
        $this->matchBy = $this->makeSetting('matchBy', self::MATCH_EMAIL, FieldConfig::TYPE_STRING, function (FieldConfig $field) {
            $this->describe($field, 'matchBy');
            $field->uiControl = FieldConfig::UI_CONTROL_SINGLE_SELECT;
            $field->availableValues = [
                self::MATCH_EMAIL => Piwik::translate('RebelSAML_MatchByEmail'),
                self::MATCH_LOGIN => Piwik::translate('RebelSAML_MatchByLogin'),
                self::MATCH_NONE => Piwik::translate('RebelSAML_MatchByNone'),
            ];
        });
        $this->defaultSites = $this->text('defaultSites', FieldConfig::UI_CONTROL_TEXT, function (FieldConfig $field) {
            $field->validate = function ($value) {
                if ($value !== '' && $value !== 'all' && !preg_match('/^\d+(\s*,\s*\d+)*$/', $value)) {
                    throw new \Exception(Piwik::translate('RebelSAML_ExceptionDefaultSites'));
                }
            };
        });
        $this->bindToBrowser = $this->checkbox('bindToBrowser', true);
        $this->idpSloUrl = $this->text('idpSloUrl', FieldConfig::UI_CONTROL_URL, function (FieldConfig $field) {
            $field->validators[] = new UrlLike();
        });
        $this->passwordLogin = $this->makeSetting('passwordLogin', self::PASSWORD_ALL, FieldConfig::TYPE_STRING, function (FieldConfig $field) {
            $this->describe($field, 'passwordLogin');
            $field->uiControl = FieldConfig::UI_CONTROL_SINGLE_SELECT;
            $field->availableValues = [
                self::PASSWORD_ALL => Piwik::translate('RebelSAML_PasswordAll'),
                self::PASSWORD_UNLINKED => Piwik::translate('RebelSAML_PasswordUnlinked'),
                self::PASSWORD_NONE => Piwik::translate('RebelSAML_PasswordNone'),
            ];
        });
        $this->breakGlass = $this->checkbox('breakGlass', true);
        $this->confirmWithoutPassword = $this->checkbox('confirmWithoutPassword', true);
    }

    private function text(string $name, string $control, ?callable $configure = null): SystemSetting
    {
        return $this->makeSetting($name, '', FieldConfig::TYPE_STRING, function (FieldConfig $field) use ($name, $control, $configure) {
            $this->describe($field, $name);
            $field->uiControl = $control;
            $field->transform = fn ($value) => trim((string) $value);
            if ($configure) {
                $configure($field);
            }
        });
    }

    private function checkbox(string $name, bool $default): SystemSetting
    {
        return $this->makeSetting($name, $default, FieldConfig::TYPE_BOOL, function (FieldConfig $field) use ($name) {
            $this->describe($field, $name);
            $field->uiControl = FieldConfig::UI_CONTROL_CHECKBOX;
        });
    }

    private function describe(FieldConfig $field, string $name): void
    {
        $key = 'RebelSAML_Setting' . ucfirst($name);
        $field->title = Piwik::translate($key);
        $field->inlineHelp = Piwik::translate($key . 'Help');
    }
}
