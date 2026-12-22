<?php

namespace APP\plugins\generic\openGraph;

use APP\template\TemplateManager;
use PKP\form\Form;
use PKP\form\validation\FormValidatorCSRF;
use PKP\form\validation\FormValidatorPost;

class OpenGraphSettingsForm extends Form
{
    public function __construct(private OpenGraphPlugin $plugin, private int $contextId)
    {
        parent::__construct($plugin->getTemplateResource('settingsForm.tpl'));
        $this->addCheck(new FormValidatorPost($this));
        $this->addCheck(new FormValidatorCSRF($this));
    }

    public function initData()
    {
        $this->setData('useReducedImage', (bool) $this->plugin->getSetting($this->contextId, 'useReducedImage'));
    }

    public function readInputData()
    {
        $this->readUserVars(['useReducedImage']);
    }

    public function fetch($request, $template = null, $display = false)
    {
        TemplateManager::getManager($request)->assign('pluginName', $this->plugin->getName());
        return parent::fetch($request, $template, $display);
    }

    public function execute(...$functionArgs)
    {
        $this->plugin->updateSetting($this->contextId, 'useReducedImage', (bool) $this->getData('useReducedImage'), 'bool');
        parent::execute(...$functionArgs);
    }
}
