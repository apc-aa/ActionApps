<?php

/**
 * Created by PhpStorm.
 * User: honzama
 * Date: 13.2.19
 * Time: 11:04
 */

namespace AA\IO\Grabber;

use AA\IO\SourceFailure;
use AA\IO\SourceRefused;
use AA_Content;
use AA_Property;
use AA_Value;
use ItemContent;

/** AA\IO\AbstractGrabber\AbstractGrabber\CSV - CSV (Comma Separated Values) format grabber */
class CSV extends AbstractGrabber
{
    /** @var string url of the file */
    protected $file = '';

    /** @var string use direct text instead of file */
    protected $direct_input = '';

    /** @var string CSV delimiter */
    protected $delimiter = '';

    /** @var string CSV enclosure */
    protected $enclosure = '';

    /** @var bool use first row as column names */
    protected $caption = '';

    /** @var string source_encoding - like windows-1250, ... - data will be converted to utf-8 */
    protected $source_encoding = '';

    /** @var string[] column names */
    protected $_colnames;
    protected $_items;


    /**
     * CSV constructor.
     * @param string $file
     * @param string $direct_input
     * @param string $delimiter
     * @param string $enclosure
     * @param bool   $caption
     * @param string $source_encoding
     */
    public function __construct($file, $direct_input = '', $delimiter = ',', $enclosure = '"', $caption = true, $source_encoding = '')
    {
        $this->file             = $file;
        $this->direct_input     = $direct_input;
        $this->delimiter        = strlen($delimiter) ? (($delimiter === '\t') ? chr(9) : $delimiter) : ','; // tabulator ascii
        $this->enclosure        = strlen($enclosure) ? $enclosure : '"';
        $this->caption          = $caption;
        $this->source_encoding  = $source_encoding;
    }

    /** name function
     * Name of the grabber - used for grabber selection box
     */
    public static function name(): string
    {
        return _m('CSV');
    }

    /** description function
     *  Description of the grabber - used as help text for the users.
     *  Description is in HTML
     */
    public static function description(): string
    {
        return _m('Import data from CSV (Comma Separated Values) format');
    }

    /** true, if grabber returns already prepared item. false, when just parsed source structure is returned which must be converted by transformations
     * @return bool
     */
    public function isDirectfill(): bool
    {
        return false;
    }

    /** getClassProperties function of AA_Serializable
     *  Used for importer and htmlSettings()
     * @return array
     */
    public static function getClassProperties(): array
    {
        $properties = [];   //                   id             name        type    multi  persistent - validator, required, help, morehelp, example
        $properties['file'] = new AA_Property('file', _m("URL of the file"), 'string', false, true);
        $properties['direct_input'] = new AA_Property('direct_input', _m("use direct text instead of file"), 'string', false, true);
        $properties['delimiter'] = new AA_Property('delimiter', _m("Delimiter of fields"), 'string', false, true, [
            'enum',
            [
                ',' => ', (' . _m('comma') . ')',
                ';' => '; (' . _m('semicolon') . ')',
                '\t' => '\t (' . _m('tab character') . ')',
                '|' => '| (' . _m('vertical bar') . ')',
                '~' => '~ (' . _m('tilde') . ')',
                '' => _m('another character'),
            ],
        ], false, '', '', ',');
        $properties['enclosure'] = new AA_Property('enclosure', _m("Enclosure"), 'string', false, true, [
            'enum',
            ['"' => '" (' . _m('double quote') . ')', "'" => '\' (' . _m('single quote') . ')'],
        ], false, '', '', '"');
        $properties['caption'] = new AA_Property('caption', _m("Use first row as field names"), 'bool', false, true);
        return $properties;
    }

    public function fetchesViaLoadData(): bool
    {
        return true;
    }

    /** loads all the data based on grabber setting and return it */
    public function getSources(): array
    {
        return [$this->loadData($this->file, $this->direct_input, '', $this->source_encoding)];
    }

    /** Possibly preparation of grabber - it is called directly before getItem()
     *  method is called - it means "we are going really to grab the data
     */
    public function prepare(): void
    {
        $this->_items    = [];
        $this->_colnames = [];
        $stream = $this->open();
        $array = $this->nextRow($stream);

        if (!$array) {
            return;
        }

        if ($this->caption) {
            $this->_colnames = $array;
            // read the first data row
            $array = $this->nextRow($stream);
        } else {
            $this->_colnames = self::numberedNames(count($array));
        }

        while ($array !== false) {
            $this->_items[] = $array;
            $array = $this->nextRow($stream);
        }
        $this->message(__CLASS__ . ' -> ' . __FUNCTION__);
        $this->message("parsed items " . count($this->_items));
        reset($this->_items);
    }

    /** The names of the columns as prepare() gives them - the first row, or field1, field2, ... when the
     *  first row is data -, without parsing the rest; [] = no first row */
    public function columnNames(): array
    {
        $row = $this->firstRow();
        return ($this->caption || !$row) ? $row : self::numberedNames(count($row));
    }

    /** @return list<string> field1 ... field$count */
    private static function numberedNames(int $count): array
    {
        return ($count > 0) ? array_map(static fn(int $i): string => "field$i", range(1, $count)) : [];
    }

    /** The first row - the column names when the first row names them - without parsing the rest */
    public function firstRow(): array
    {
        return $this->nextRow($this->open()) ?: [];
    }

    /** A mistyped address is often answered 200 with a page of the site; it would read as a file of
     *  one column. Told by how a page starts - maybe after an XML prolog or comments.
     *  @throws SourceRefused */
    public static function refuseWebPage(string $data): void
    {
        if (preg_match('/^(?:\xEF\xBB\xBF)?\s*(?:<\?xml[^>]*\?>\s*)?(?:<!--.*?-->\s*)*<(?:!DOCTYPE\s+html|html|head|body)[\s>]/is', substr($data, 0, 4096)) === 1) {
            throw new SourceRefused('SOURCE', 'A web page came in place of the data file', SourceFailure::WEB_PAGE);
        }
    }

    /** @return resource the data as a stream
     *  @throws SourceRefused a web page in place of the file */
    private function open()
    {
        $data = implode('', $this->getSources());
        self::refuseWebPage($data);
        // Excel's "CSV UTF-8" starts with a BOM; it would stick to the first column name
        if (str_starts_with($data, "\xEF\xBB\xBF")) {
            $data = substr($data, 3);
        }
        // fgetcsv works on streams - we have to use stream (we do not want to use str_getcsv() - it is hard to work with \n inside fields)
        $stream = fopen('php://memory', 'rb+');
        fwrite($stream, $data);
        rewind($stream);
        return $stream;
    }

    /**
     * The next row, blank lines skipped - fgetcsv() gives [null] for them, which would become an item
     * without values. false at the end.
     * @param resource $stream
     * @return array<int, ?string>|false
     */
    private function nextRow($stream): array|false
    {
        do {
            $row = fgetcsv($stream, 0, $this->delimiter, $this->enclosure, '\\');
        } while ($row === [null]);
        return $row;
    }

    /** Method called by the AA\IO\Saver to get next item from the data input */
    public function getItem(): ?AA_Content
    {
        if (false === ($data = current($this->_items))) {
            return null;
        }
        next($this->_items);

        $item = new ItemContent();
        foreach ($this->_colnames as $k => $colname) {
            // flag 0: plain text - a transformation copying the value as it is (copyfield) stores it so
            $item->setAaValue($colname, new AA_Value([['value' => $data[$k] ?? null, 'flag' => 0]]));
        }
        return $item;
    }

    /** finish function
     *  Function called by AA\IO\Saver after we get the last item from the data
     *  input
     */
    public function finish() {}
}
