<?php
namespace Kanboard\Plugin\Recall;

use Kanboard\Core\Plugin\Base;
use Kanboard\Plugin\Recall\Api\Procedure;
use Kanboard\Plugin\Recall\Model\Cards;
use Kanboard\Plugin\Recall\Model\McpTools;

class Plugin extends Base
{
    public function initialize()
    {
        $this->container['recallCards'] = static fn ($c) => new Cards($c);
        if (isset($this->container['api'])) {
            $this->api->getProcedureHandler()->withObject(new Procedure($this->container));
        }
        if (!isset($this->container['hook'])) {
            return;
        }
        $this->hook->on('template:header:dropdown', ['template'=>'Recall:recall/link']);
        $this->hook->on('template:task:show:before-description', ['template'=>'Recall:recall/task']);
        $this->hook->on('kit:apps', fn () => [[
            'id'=>'recall.review', 'label'=>t('Recall'), 'icon'=>'graduation-cap',
            'keywords'=>['flashcards', 'spaced repetition', 'review', 'learning', 'study'],
            'route'=>['RecallController', 'index', 'plugin'=>'Recall'],
            'can'=>fn (array $user): bool => $this->helper->user->hasAccess('RecallController', 'index'),
        ]]);
    }

    public function onStartup()
    {
        if (strcasecmp((string) $this->router->getPlugin(), 'Recall') === 0
            || strcasecmp((string) $this->router->getController(), 'TaskViewController') === 0) {
            foreach (['css', 'js'] as $type) {
                $this->hook->on('template:layout:'.$type, ['template'=>'plugins/Recall/Assets/recall.'.$type]);
            }
        }
    }

    /** Local handlers behind mcp-tools.json, called by McpServer when it is installed. */
    public function getMcpHandlers(): array
    {
        return (new McpTools($this->container))->handlers();
    }

    public function getPluginName() { return 'Recall'; }
    public function getPluginAuthor() { return 'Carmelo Santana'; }
    public function getPluginVersion() { return json_decode(file_get_contents(__DIR__.'/plugin.json'), true)['version']; }
    public function getCompatibleVersion() { return '>=1.2.47'; }
    public function getPluginDescription() { return t('Turn what a finished task taught you into private flashcards and review each one before you forget it.'); }
    public function getPluginHomepage() { return 'https://github.com/carmelosantana/kanboard-recall'; }
    public function getPluginLicense() { return 'MIT'; }
}
