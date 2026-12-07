<?php

declare(strict_types=1);

namespace App\Filament\App\Clusters\Integrations\Pages;

use App\Filament\App\Clusters\Integrations;
use App\Filament\App\Resources\PassportTokenResource;
use BackedEnum;
use BezhanSalleh\FilamentShield\Support\Utils;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\CodeEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Phiki\Grammar\Grammar;
use UnitEnum;

use function sprintf;

class ConnectAiTools extends Page
{
    public string $serverUrl = '';

    protected static ?string $cluster = Integrations::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCpuChip;

    protected static string|UnitEnum|null $navigationGroup = 'Services';

    protected static ?string $navigationLabel = 'Connect AI Tools';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'Connect AI Tools';

    protected ?string $subheading = 'Connect Claude, ChatGPT, Gemini, Grok and other AI tools to PERSCOM through the Model Context Protocol (MCP).';

    public static function canAccess(): bool
    {
        return parent::canAccess()
            && Auth::user()->hasRole(Utils::getSuperAdminName())
            && ! App::isDemo();
    }

    public function mount(): void
    {
        $this->serverUrl = route('mcp.server');
    }

    public function content(Schema $schema): Schema
    {
        $url = $this->serverUrl;

        return $schema
            ->components([
                Section::make('MCP Server')
                    ->description(
                        'AI tools can look up members, the organization structure and personnel records, and learn '
                        .'how to use the PERSCOM API. They never change records. With the manage:apikey scope, they '
                        .'can create, rotate and revoke your own API keys.',
                    )
                    ->schema([
                        TextInput::make('serverUrl')
                            ->label('Server URL')
                            ->disabled()
                            ->dehydrated(false)
                            ->copyable(copyMessage: 'Copied'),
                        TextEntry::make('access')
                            ->hiddenLabel()
                            ->state('Each person signs in with their own PERSCOM account. They only see what their account is allowed to see and what they approve when connecting.'),
                    ]),
                Tabs::make('Tools')
                    ->persistTabInQueryString()
                    ->tabs([
                        Tab::make('Claude')
                            ->icon(Heroicon::OutlinedChatBubbleLeftRight)
                            ->schema([
                                $this->steps('claude_steps', [
                                    'Open Claude on the web, desktop or mobile and go to Settings, then Connectors.',
                                    'Choose Add Custom Connector, name it PERSCOM and paste the server URL.',
                                    'Select Connect and sign in to PERSCOM when prompted.',
                                ]),
                                $this->note('claude_note', 'Organization owners on Team and Enterprise plans add custom connectors for everyone from the organization settings.'),
                            ]),
                        Tab::make('Claude Code')
                            ->icon(Heroicon::OutlinedCommandLine)
                            ->schema([
                                $this->note('claude_code_note', 'Run this in your terminal, then use /mcp inside Claude Code to sign in.'),
                                $this->code('claude_code', sprintf('claude mcp add --transport http perscom %s', $url), Grammar::Shellscript),
                            ]),
                        Tab::make('ChatGPT')
                            ->icon(Heroicon::OutlinedChatBubbleOvalLeft)
                            ->schema([
                                $this->steps('chatgpt_steps', [
                                    'In ChatGPT, open Settings, then Apps, then Advanced settings, and turn on Developer Mode.',
                                    'Choose Create, name the app PERSCOM and paste the server URL.',
                                    'Choose OAuth for authentication, save, and sign in to PERSCOM when prompted.',
                                ]),
                                $this->note('chatgpt_note', 'Custom apps are only offered on some ChatGPT plans, and the settings menu may be named Connectors in older versions.'),
                            ]),
                        Tab::make('Gemini')
                            ->icon(Heroicon::OutlinedSparkles)
                            ->schema([
                                $this->note('gemini_note', 'Add PERSCOM to Gemini CLI in ~/.gemini/settings.json, or .gemini/settings.json in a project. Gemini CLI opens a browser to sign in the first time PERSCOM is used, or run /mcp auth perscom.'),
                                $this->code('gemini', $this->configJson(['httpUrl' => $url]), Grammar::Json),
                            ]),
                        Tab::make('Grok')
                            ->icon(Heroicon::OutlinedBolt)
                            ->schema([
                                $this->steps('grok_steps', [
                                    'Go to grok.com/connectors and choose New Connector, then Custom.',
                                    'Name it PERSCOM, paste the server URL and sign in to PERSCOM when prompted.',
                                ]),
                                $this->note('grok_api_note', 'Custom connectors require a paid Grok plan. To use PERSCOM from the xAI API instead, add it as a remote MCP tool with a PERSCOM API key.'),
                                $this->code('grok_api', (string) json_encode([
                                    'type' => 'mcp',
                                    'server_label' => 'perscom',
                                    'server_url' => $url,
                                    'authorization' => 'YOUR_PERSCOM_API_KEY',
                                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), Grammar::Json),
                            ]),
                        Tab::make('Cursor')
                            ->icon(Heroicon::OutlinedCursorArrowRays)
                            ->schema([
                                $this->note('cursor_note', 'Add this to .cursor/mcp.json in your project, or ~/.cursor/mcp.json for every project. Cursor asks you to sign in the first time PERSCOM is used.'),
                                $this->code('cursor', $this->configJson(['url' => $url]), Grammar::Json),
                            ]),
                        Tab::make('VS Code')
                            ->icon(Heroicon::OutlinedCodeBracket)
                            ->schema([
                                $this->note('vscode_note', 'Add this to .vscode/mcp.json, or run MCP: Add Server from the Command Palette and choose HTTP. GitHub Copilot asks you to sign in the first time PERSCOM is used.'),
                                $this->code('vscode', (string) json_encode(
                                    ['servers' => ['perscom' => ['type' => 'http', 'url' => $url]]],
                                    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR,
                                ), Grammar::Json),
                            ]),
                        Tab::make('Other Tools')
                            ->icon(Heroicon::OutlinedWrenchScrewdriver)
                            ->schema([
                                $this->note('other_note', "Any tool that supports remote MCP servers over Streamable HTTP can connect with the server URL. Tools that sign in with OAuth discover PERSCOM's sign-in automatically."),
                                $this->note('other_api_key', 'For tools that cannot sign in, create an API key with the view scopes you want to share and send it as a bearer token in the Authorization header.'),
                                TextEntry::make('api_keys')
                                    ->hiddenLabel()
                                    ->state('Manage API Keys')
                                    ->url(PassportTokenResource::getUrl())
                                    ->color('primary'),
                            ]),
                    ]),
            ]);
    }

    /**
     * Build a bulleted list of setup steps.
     *
     * @param  string[]  $steps
     */
    protected function steps(string $name, array $steps): TextEntry
    {
        return TextEntry::make($name)
            ->hiddenLabel()
            ->state($steps)
            ->listWithLineBreaks()
            ->bulleted();
    }

    protected function note(string $name, string $text): TextEntry
    {
        return TextEntry::make($name)
            ->hiddenLabel()
            ->state($text)
            ->color('gray');
    }

    protected function code(string $name, string $code, Grammar $grammar): CodeEntry
    {
        return CodeEntry::make($name)
            ->hiddenLabel()
            ->state($code)
            ->grammar($grammar)
            ->copyable();
    }

    /**
     * Encode the server entry as an MCP client config file.
     *
     * @param  array<string, mixed>  $server
     */
    protected function configJson(array $server): string
    {
        return (string) json_encode(
            ['mcpServers' => ['perscom' => $server]],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR,
        );
    }
}
