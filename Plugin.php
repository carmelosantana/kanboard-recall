<?php
namespace Kanboard\Plugin\Recall;

use Kanboard\Core\Plugin\Base;

class Plugin extends Base
{
    public function initialize()
    {
    }

    public function getPluginName() { return 'Recall'; }
    public function getPluginAuthor() { return 'Carmelo Santana'; }
    public function getPluginVersion() { return json_decode(file_get_contents(__DIR__.'/plugin.json'), true)['version']; }
    public function getCompatibleVersion() { return '>=1.2.47'; }
    public function getPluginDescription() { return t('Turn what a finished task taught you into private flashcards and review each one before you forget it.'); }
    public function getPluginHomepage() { return 'https://github.com/carmelosantana/kanboard-recall'; }
    public function getPluginLicense() { return 'MIT'; }
}
